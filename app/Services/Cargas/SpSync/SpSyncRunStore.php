<?php

namespace App\Services\Cargas\SpSync;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\LaravelIgnition\Recorders\QueryRecorder\QueryRecorder;

final class SpSyncRunStore
{
    /** @param array<int, array{sequence:int,payload:array<string,mixed>,row_checksum:string}> $rows */
    public function stage(string $runId, array $rows): void
    {
        $this->insertStageRows('sp_sync_staging', $runId, $rows);
    }

    /** @param array<int, array{sequence:int,payload:array<string,mixed>,row_checksum:string}> $rows */
    public function stageLocal(string $runId, array $rows): void
    {
        $this->insertStageRows('sp_sync_local_staging', $runId, $rows);
    }

    public function create(string $runId, string $process, string $from, string $to, bool $allowEmpty, ?SpSyncManifest $manifest, SpSyncPolicy $policy, bool $dryRun = false): void
    {
        $now = now();

        DB::table('sp_sync_runs')->insert([
            'id' => $runId,
            'process' => $process,
            'sync_mode' => $policy->mode,
            'dry_run' => $dryRun,
            'range_start' => $from,
            'range_end' => $to,
            'expected_count' => $manifest?->expectedCount,
            'expected_checksum' => $manifest?->checksum(),
            'manifest_reference' => $manifest?->reference,
            'empty_replacement_authorized' => $allowEmpty,
            'source_loss_authorized' => $policy->allowSourceLoss,
            'change_reference' => $policy->changeReference,
            'status' => 'extracting',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function recordSourceAttempt(string $runId, int $attempt): void
    {
        DB::table('sp_sync_runs')->where('id', $runId)->update(['source_attempts' => $attempt, 'updated_at' => now()]);
    }

    public function recordExtraction(string $runId, int $fetched, int $valid, int $rejected, string $actualChecksum, int $durationMs): void
    {
        DB::table('sp_sync_runs')->where('id', $runId)->update([
            'fetched_count' => $fetched,
            'valid_count' => $valid,
            'rejected_count' => $rejected,
            'actual_checksum' => $actualChecksum,
            'duration_ms' => $durationMs,
            'status' => 'validating',
            'updated_at' => now(),
        ]);
    }

    public function recordOperationalAssessment(string $runId, int $localCount, string $localChecksum, int $missingCount, int $addedCount): void
    {
        DB::table('sp_sync_runs')->where('id', $runId)->update([
            'local_count' => $localCount,
            'local_checksum' => $localChecksum,
            'missing_count' => $missingCount,
            'added_count' => $addedCount,
            'updated_at' => now(),
        ]);
    }

    public function markValidated(string $runId, bool $verified, int $durationMs): void
    {
        DB::table('sp_sync_runs')->where('id', $runId)->update([
            'manifest_verified' => $verified,
            'status' => $verified ? 'validated' : 'validated_unverified',
            'duration_ms' => $durationMs,
            'updated_at' => now(),
        ]);
    }

    public function markPromoted(string $runId, int $replaced, int $promoted, int $durationMs, bool $manifestVerified = true, ?string $snapshotId = null): void
    {
        DB::table('sp_sync_runs')->where('id', $runId)->update([
            'manifest_verified' => $manifestVerified,
            'snapshot_id' => $snapshotId,
            'replaced_count' => $replaced,
            'promoted_count' => $promoted,
            'status' => 'completed',
            'duration_ms' => $durationMs,
            'updated_at' => now(),
        ]);
    }

    public function markNoChanges(string $runId, int $durationMs, bool $manifestVerified = false): void
    {
        DB::table('sp_sync_runs')->where('id', $runId)->update([
            'manifest_verified' => $manifestVerified,
            'status' => 'completed_no_changes',
            'duration_ms' => $durationMs,
            'updated_at' => now(),
        ]);
    }

    public function markFailed(string $runId, string $errorCode, string $message, int $fetched, int $valid, int $rejected, int $durationMs): void
    {
        DB::table('sp_sync_runs')->where('id', $runId)->update([
            'fetched_count' => $fetched,
            'valid_count' => $valid,
            'rejected_count' => $rejected,
            'status' => 'failed',
            'duration_ms' => $durationMs,
            'error_code' => $errorCode,
            'error_message' => mb_substr($message, 0, 500),
            'updated_at' => now(),
        ]);
    }

    public function markCleanupPending(string $runId): void
    {
        DB::table('sp_sync_runs')->where('id', $runId)->update([
            'status' => 'completed_cleanup_pending',
            'error_code' => 'staging_cleanup_failed',
            'error_message' => 'La promoción terminó, pero el staging requiere limpieza.',
            'updated_at' => now(),
        ]);
    }

    public function checksum(string $runId): string
    {
        return $this->tableChecksum('sp_sync_staging', 'run_id', $runId);
    }

    public function localChecksum(string $runId): string
    {
        return $this->tableChecksum('sp_sync_local_staging', 'run_id', $runId);
    }

    /** @param array<string,mixed> $payload */
    public function rowChecksum(array $payload): string
    {
        ksort($payload);

        return hash('sha256', json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION,
        ));
    }

    /** @return array{missing:int,added:int} */
    public function multiplicityDifference(string $runId): array
    {
        $source = $this->checksumCountsQuery('sp_sync_staging', 'run_id', $runId);
        $local = $this->checksumCountsQuery('sp_sync_local_staging', 'run_id', $runId);
        $missing = (int) (DB::query()
            ->fromSub(clone $local, 'local_counts')
            ->leftJoinSub(clone $source, 'source_counts', 'source_counts.row_checksum', '=', 'local_counts.row_checksum')
            ->selectRaw('COALESCE(SUM(CASE WHEN local_counts.row_count > COALESCE(source_counts.row_count, 0) THEN local_counts.row_count - COALESCE(source_counts.row_count, 0) ELSE 0 END), 0) AS difference')
            ->value('difference') ?? 0);
        $added = (int) (DB::query()
            ->fromSub(clone $source, 'source_counts')
            ->leftJoinSub(clone $local, 'local_counts', 'local_counts.row_checksum', '=', 'source_counts.row_checksum')
            ->selectRaw('COALESCE(SUM(CASE WHEN source_counts.row_count > COALESCE(local_counts.row_count, 0) THEN source_counts.row_count - COALESCE(local_counts.row_count, 0) ELSE 0 END), 0) AS difference')
            ->value('difference') ?? 0);

        return compact('missing', 'added');
    }

    /** @param callable(array<int, array<string,mixed>>):void $consumer */
    public function eachPayloadBatch(string $runId, int $size, callable $consumer): void
    {
        $this->eachTablePayloadBatch('sp_sync_staging', 'run_id', $runId, $size, $consumer);
    }

    /** @param callable(array<int, array<string,mixed>>):void $consumer */
    public function eachSnapshotPayloadBatch(string $snapshotId, int $size, callable $consumer): void
    {
        $this->eachTablePayloadBatch('sp_sync_snapshot_rows', 'snapshot_id', $snapshotId, $size, $consumer);
    }

    public function createSnapshot(string $runId, string $process, string $from, string $to, int $recordCount, string $checksum): string
    {
        $snapshotId = (string) Str::uuid();
        $now = now();
        $retentionDays = max(1, (int) config('sp_sync.snapshot_retention_days', 30));

        DB::table('sp_sync_snapshots')->insert([
            'id' => $snapshotId,
            'run_id' => $runId,
            'process' => $process,
            'range_start' => $from,
            'range_end' => $to,
            'record_count' => $recordCount,
            'checksum' => $checksum,
            'status' => 'available',
            'backed_up_at' => $now,
            'expires_at' => $now->copy()->addDays($retentionDays),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('sp_sync_snapshot_rows')->insertUsing(
            ['snapshot_id', 'sequence', 'payload', 'row_checksum'],
            DB::table('sp_sync_local_staging')->where('run_id', $runId)
                ->selectRaw('? as snapshot_id, sequence, payload, row_checksum', [$snapshotId]),
        );

        $actualCount = DB::table('sp_sync_snapshot_rows')->where('snapshot_id', $snapshotId)->count();
        $actualChecksum = $this->snapshotChecksum($snapshotId);

        if ($actualCount !== $recordCount || ! hash_equals($checksum, $actualChecksum)) {
            throw new SpSyncException('snapshot_verification_failed', 'No se pudo verificar el respaldo previo; se revirtió la promoción.');
        }

        return $snapshotId;
    }

    public function snapshotChecksum(string $snapshotId): string
    {
        return $this->tableChecksum('sp_sync_snapshot_rows', 'snapshot_id', $snapshotId);
    }

    public function cleanupSource(string $runId): void
    {
        DB::table('sp_sync_staging')->where('run_id', $runId)->delete();
    }

    public function cleanupLocal(string $runId): void
    {
        DB::table('sp_sync_local_staging')->where('run_id', $runId)->delete();
    }

    public function cleanup(string $runId): void
    {
        $this->cleanupSource($runId);
        $this->cleanupLocal($runId);
    }

    public function withoutQueryRecording(callable $callback): mixed
    {
        $connection = DB::connection();
        $wasLogging = $connection->logging();
        $connection->disableQueryLog();
        $connection->flushQueryLog();

        $recorder = null;
        $previousMaxQueries = null;
        $previousReportBindings = null;
        $recorderClass = QueryRecorder::class;

        if (class_exists($recorderClass) && app()->bound($recorderClass)) {
            $recorder = app($recorderClass);
            $previousMaxQueries = $recorder->getMaxQueries();
            $previousReportBindings = $recorder->getReportBindings();
            // MaxQueries=1 avoids array_slice(..., -0) keeping all queries in QueryRecorder.
            $recorder->setReportBindings(false);
            $recorder->setMaxQueries(1);
            $recorder->reset();
        }

        try {
            return $callback();
        } finally {
            if ($recorder !== null) {
                $recorder->reset();
                $recorder->setReportBindings((bool) $previousReportBindings);
                $recorder->setMaxQueries($previousMaxQueries);
            }

            if ($wasLogging) {
                $connection->enableQueryLog();
            }
        }
    }

    /** @return array<string,mixed>|null */
    public function stats(string $runId): ?array
    {
        $row = DB::table('sp_sync_runs')->where('id', $runId)->first();

        return $row === null ? null : (array) $row;
    }

    /** @param array<int, array{sequence:int,payload:array<string,mixed>,row_checksum:string}> $rows */
    private function insertStageRows(string $table, string $runId, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        // The ETL batch remains 2,000 rows, while smaller SQL statements avoid
        // duplicating several megabytes of JSON bindings in PDO at once.
        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table($table)->insert(array_map(static fn (array $row): array => [
                'run_id' => $runId,
                'sequence' => $row['sequence'],
                'payload' => json_encode($row['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION),
                'row_checksum' => $row['row_checksum'],
            ], $chunk));
        }
    }

    private function tableChecksum(string $table, string $foreignKey, string $id): string
    {
        $context = hash_init('sha256');
        $lastChecksum = null;
        $lastId = 0;

        while (true) {
            $query = DB::table($table)
                ->where($foreignKey, $id)
                ->select(['id', 'row_checksum'])
                ->orderBy('row_checksum')
                ->orderBy('id')
                ->limit(SpSyncPipeline::BATCH_SIZE);

            if ($lastChecksum !== null) {
                $query->where(function (Builder $cursor) use ($lastChecksum, $lastId): void {
                    $cursor->where('row_checksum', '>', $lastChecksum)
                        ->orWhere(function (Builder $tie) use ($lastChecksum, $lastId): void {
                            $tie->where('row_checksum', '=', $lastChecksum)
                                ->where('id', '>', $lastId);
                        });
                });
            }

            $rows = $query->get();
            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                hash_update($context, $row->row_checksum."\n");
                $lastChecksum = (string) $row->row_checksum;
                $lastId = (int) $row->id;
            }
        }

        return hash_final($context);
    }

    private function checksumCountsQuery(string $table, string $foreignKey, string $id): Builder
    {
        return DB::table($table)
            ->where($foreignKey, $id)
            ->select('row_checksum')
            ->selectRaw('COUNT(*) as row_count')
            ->groupBy('row_checksum');
    }

    /** @param callable(array<int, array<string,mixed>>):void $consumer */
    private function eachTablePayloadBatch(string $table, string $foreignKey, string $id, int $size, callable $consumer): void
    {
        DB::table($table)->where($foreignKey, $id)->orderBy('id')->chunkById($size, function ($rows) use ($consumer): void {
            $batch = [];

            foreach ($rows as $row) {
                $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($payload)) {
                    throw new \UnexpectedValueException('El staging contiene un payload inválido.');
                }
                $batch[] = $payload;
            }

            $consumer($batch);
        });
    }
}
