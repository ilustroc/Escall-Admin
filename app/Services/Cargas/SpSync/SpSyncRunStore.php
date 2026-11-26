<?php

namespace App\Services\Cargas\SpSync;

use Illuminate\Support\Facades\DB;

final class SpSyncRunStore
{
    /** @param array<int, array{sequence:int,payload:array<string,mixed>,row_checksum:string}> $rows */
    public function stage(string $runId, array $rows): void
    {
        if ($rows === []) {
            return;
        }

        DB::table('sp_sync_staging')->insert(array_map(
            static fn (array $row): array => [
                'run_id' => $runId,
                'sequence' => $row['sequence'],
                'payload' => json_encode(
                    $row['payload'],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
                ),
                'row_checksum' => $row['row_checksum'],
            ],
            $rows,
        ));
    }

    public function create(
        string $runId,
        string $process,
        string $from,
        string $to,
        bool $allowEmpty,
        ?SpSyncManifest $manifest,
    ): void {
        $now = now();

        DB::table('sp_sync_runs')->insert([
            'id' => $runId,
            'process' => $process,
            'range_start' => $from,
            'range_end' => $to,
            'expected_count' => $manifest?->expectedCount,
            'expected_checksum' => $manifest?->checksum(),
            'manifest_reference' => $manifest?->reference,
            'empty_replacement_authorized' => $allowEmpty,
            'status' => 'extracting',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function recordExtraction(
        string $runId,
        int $fetched,
        int $valid,
        int $rejected,
        string $actualChecksum,
        int $durationMs,
    ): void {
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

    public function markValidated(string $runId, bool $verified, int $durationMs): void
    {
        DB::table('sp_sync_runs')->where('id', $runId)->update([
            'manifest_verified' => $verified,
            'status' => $verified ? 'validated' : 'validated_unverified',
            'duration_ms' => $durationMs,
            'updated_at' => now(),
        ]);
    }

    public function markPromoted(
        string $runId,
        int $replaced,
        int $promoted,
        int $durationMs,
    ): void {
        DB::table('sp_sync_runs')->where('id', $runId)->update([
            'manifest_verified' => true,
            'replaced_count' => $replaced,
            'promoted_count' => $promoted,
            'status' => 'completed',
            'duration_ms' => $durationMs,
            'updated_at' => now(),
        ]);
    }

    public function markFailed(
        string $runId,
        string $errorCode,
        string $message,
        int $fetched,
        int $valid,
        int $rejected,
        int $durationMs,
    ): void {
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
        $context = hash_init('sha256');

        foreach (
            DB::table('sp_sync_staging')
                ->where('run_id', $runId)
                ->orderBy('row_checksum')
                ->orderBy('id')
                ->cursor() as $row
        ) {
            hash_update($context, $row->row_checksum."\n");
        }

        return hash_final($context);
    }

    /** @param callable(array<int, array<string,mixed>>):void $consumer */
    public function eachPayloadBatch(string $runId, int $size, callable $consumer): void
    {
        DB::table('sp_sync_staging')
            ->where('run_id', $runId)
            ->orderBy('id')
            ->chunkById($size, function ($rows) use ($consumer): void {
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

    public function cleanup(string $runId): void
    {
        DB::table('sp_sync_staging')->where('run_id', $runId)->delete();
    }

    /** @return array<string,mixed>|null */
    public function stats(string $runId): ?array
    {
        $row = DB::table('sp_sync_runs')->where('id', $runId)->first();

        return $row === null ? null : (array) $row;
    }
}
