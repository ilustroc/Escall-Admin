<?php

namespace App\Services\Cargas\SpSync;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SpSyncSnapshotService
{
    public function __construct(
        private readonly SpSyncRunStore $runs,
        private readonly SpPeriodLock $periodLock,
    ) {}

    /**
     * Restores the operational content (mapped payload rows) of a period from
     * a verified snapshot. Surrogate auto-increment IDs and batch timestamps
     * (`created_at`/`updated_at` on `gestiones`) are regenerated identically to
     * a normal SP sync, as no other module persists foreign keys against them;
     * this is not a bit-for-bit physical row copy.
     *
     * @return array{snapshot_id:string,process:string,restored:int,reference:string,newer_changes_authorized:bool}
     */
    public function restore(string $snapshotId, string $reference, bool $allowNewerChanges = false): array
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]{0,254}$/', $reference) !== 1) {
            throw new \InvalidArgumentException('La restauración requiere una referencia técnica válida.');
        }

        $snapshot = DB::table('sp_sync_snapshots')->where('id', $snapshotId)->first();
        if ($snapshot === null) {
            throw new SpSyncException('snapshot_not_found', 'No existe el snapshot solicitado.');
        }
        if (! in_array($snapshot->status, ['available', 'restored'], true)) {
            throw new SpSyncException('snapshot_not_restorable', 'El payload del snapshot ya no está disponible para restauración.');
        }
        if (! in_array($snapshot->process, ['gestiones', 'llamadas'], true)) {
            throw new SpSyncException('snapshot_process_invalid', 'El snapshot corresponde a un proceso no soportado.');
        }

        $from = CarbonImmutable::parse($snapshot->range_start, 'America/Lima');
        $to = CarbonImmutable::parse($snapshot->range_end, 'America/Lima');
        $this->periodLock->acquire($snapshot->process, $from, $to);

        try {
            $this->runs->withoutQueryRecording(function () use ($snapshotId, $reference, $from, $to, $allowNewerChanges): void {
                DB::transaction(function () use ($snapshotId, $reference, $from, $to, $allowNewerChanges): void {
                    $snapshot = DB::table('sp_sync_snapshots')->where('id', $snapshotId)->lockForUpdate()->first();
                    if ($snapshot === null || ! in_array($snapshot->status, ['available', 'restored'], true)) {
                        throw new SpSyncException('snapshot_not_restorable', 'El payload del snapshot ya no está disponible para restauración.');
                    }

                    $rowCount = DB::table('sp_sync_snapshot_rows')->where('snapshot_id', $snapshotId)->count();
                    if ($rowCount !== (int) $snapshot->record_count || ! hash_equals((string) $snapshot->checksum, $this->runs->snapshotChecksum($snapshotId))) {
                        throw new SpSyncException('snapshot_verification_failed', 'El snapshot no superó la verificación de cantidad y checksum.');
                    }

                    $run = DB::table('sp_sync_runs')->where('id', $snapshot->run_id)->first();
                    if ($run === null || $run->actual_checksum === null) {
                        throw new SpSyncException('snapshot_run_missing', 'No existe la auditoría original necesaria para validar la restauración.');
                    }

                    $table = (string) $snapshot->process;
                    $rangeStart = $table === 'gestiones' ? $from->toDateString() : $from->format('Y-m-d H:i:s');
                    $rangeEnd = $table === 'gestiones' ? $to->toDateString() : $to->format('Y-m-d H:i:s');
                    $current = $this->targetFingerprint($table, $rangeStart, $rangeEnd, true);
                    $targetChanged = $current['count'] !== (int) $run->promoted_count
                        || ! hash_equals((string) $run->actual_checksum, $current['checksum']);

                    if ($targetChanged && ! $allowNewerChanges) {
                        throw new SpSyncException(
                            'snapshot_target_changed',
                            'El periodo cambió después de crear el snapshot; la restauración requiere revisión y autorización reforzada.',
                        );
                    }

                    DB::table($table)
                        ->where('fecha_gestion', '>=', $rangeStart)
                        ->where('fecha_gestion', '<', $rangeEnd)
                        ->delete();

                    $restored = 0;
                    $this->runs->eachSnapshotPayloadBatch($snapshotId, SpSyncPipeline::BATCH_SIZE, function (array $batch) use ($table, &$restored): void {
                        if ($table === 'gestiones') {
                            $now = now()->toDateTimeString();
                            $batch = array_map(static fn (array $row): array => array_merge($row, [
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]), $batch);
                        }
                        foreach (array_chunk($batch, 250) as $chunk) {
                            DB::table($table)->insert($chunk);
                        }
                        $restored += count($batch);
                    });

                    if ($restored !== (int) $snapshot->record_count) {
                        throw new SpSyncException('snapshot_restore_count_mismatch', 'La restauración no insertó todas las filas; se revirtió completamente.');
                    }

                    DB::table('sp_sync_snapshots')->where('id', $snapshotId)->update([
                        'status' => 'restored',
                        'restored_at' => now(),
                        'restore_reference' => $reference,
                        'pre_restore_count' => $current['count'],
                        'pre_restore_checksum' => $current['checksum'],
                        'newer_changes_authorized' => $allowNewerChanges,
                        'updated_at' => now(),
                    ]);
                }, 1);
            });
        } finally {
            $this->periodLock->release();
        }

        return [
            'snapshot_id' => $snapshotId,
            'process' => (string) $snapshot->process,
            'restored' => (int) $snapshot->record_count,
            'reference' => $reference,
            'newer_changes_authorized' => $allowNewerChanges,
        ];
    }

    public function pruneExpired(bool $dryRun = false): int
    {
        $query = DB::table('sp_sync_snapshots')
            ->whereIn('status', ['available', 'restored'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now());
        $count = $query->count();

        if ($dryRun || $count === 0) {
            return $count;
        }

        $query->orderBy('id')->chunkById(100, function ($snapshots): void {
            DB::transaction(function () use ($snapshots): void {
                $ids = $snapshots->pluck('id')->all();
                DB::table('sp_sync_snapshots')->whereIn('id', $ids)->lockForUpdate()->get();
                DB::table('sp_sync_snapshot_rows')->whereIn('snapshot_id', $ids)->delete();
                DB::table('sp_sync_snapshots')->whereIn('id', $ids)->update([
                    'status' => 'pruned',
                    'updated_at' => now(),
                ]);
            });
        }, 'id');

        return $count;
    }

    /** @return array{runs:int,source_rows:int,local_rows:int} */
    public function cleanupStaleStaging(bool $dryRun = false): array
    {
        $staleMinutes = max(360, (int) config('sp_sync.staging_stale_minutes', 420));
        $query = DB::table('sp_sync_runs')
            ->where('updated_at', '<=', now()->subMinutes($staleMinutes))
            ->where(function ($candidate): void {
                $candidate->whereExists(function ($staging): void {
                    $staging->selectRaw('1')->from('sp_sync_staging')->whereColumn('sp_sync_staging.run_id', 'sp_sync_runs.id');
                })->orWhereExists(function ($staging): void {
                    $staging->selectRaw('1')->from('sp_sync_local_staging')->whereColumn('sp_sync_local_staging.run_id', 'sp_sync_runs.id');
                });
            });

        $ids = $query->pluck('id')->all();
        $result = [
            'runs' => count($ids),
            'source_rows' => $ids === [] ? 0 : DB::table('sp_sync_staging')->whereIn('run_id', $ids)->count(),
            'local_rows' => $ids === [] ? 0 : DB::table('sp_sync_local_staging')->whereIn('run_id', $ids)->count(),
        ];

        if ($dryRun || $ids === []) {
            return $result;
        }

        foreach (array_chunk($ids, 100) as $chunk) {
            DB::transaction(function () use ($chunk): void {
                DB::table('sp_sync_runs')->whereIn('id', $chunk)->lockForUpdate()->get();
                DB::table('sp_sync_staging')->whereIn('run_id', $chunk)->delete();
                DB::table('sp_sync_local_staging')->whereIn('run_id', $chunk)->delete();
                DB::table('sp_sync_runs')
                    ->whereIn('id', $chunk)
                    ->whereIn('status', ['extracting', 'validating', 'validated', 'validated_unverified'])
                    ->update([
                        'status' => 'failed',
                        'error_code' => 'stale_staging_cleaned',
                        'error_message' => 'La ejecución quedó abandonada y su staging vencido fue depurado.',
                        'updated_at' => now(),
                    ]);
            });
        }

        return $result;
    }

    /** @return array{count:int,checksum:string} */
    private function targetFingerprint(string $process, string $from, string $to, bool $lockForUpdate): array
    {
        $query = DB::table($process)
            ->where('fecha_gestion', '>=', $from)
            ->where('fecha_gestion', '<', $to)
            ->orderBy('id');

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        $hashes = [];
        $query->chunkById(SpSyncPipeline::BATCH_SIZE, function ($rows) use ($process, &$hashes): void {
            foreach ($rows as $row) {
                $payload = $process === 'gestiones'
                    ? SpSyncTargetPayload::gestion($row)
                    : SpSyncTargetPayload::llamada($row);
                $hashes[] = $this->runs->rowChecksum($payload);
            }
        });

        sort($hashes, SORT_STRING);
        $context = hash_init('sha256');
        foreach ($hashes as $hash) {
            hash_update($context, $hash."\n");
        }

        return ['count' => count($hashes), 'checksum' => hash_final($context)];
    }
}
