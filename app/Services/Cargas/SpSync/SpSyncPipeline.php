<?php

namespace App\Services\Cargas\SpSync;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class SpSyncPipeline
{
    public const BATCH_SIZE = 2000;

    public function __construct(
        private readonly SpSyncRunStore $runs,
        private readonly SpPeriodLock $periodLock,
    ) {}

    /**
     * @param  callable():iterable<array<string,mixed>>  $source
     * @param  callable(array<string,mixed>):?array<string,mixed>  $map
     * @param  callable(array<string,mixed>):bool  $isWithinRange
     * @param  callable(string,SpSyncRunStore):array{replaced:int,promoted:int}  $promote
     * @return array<string,mixed>
     */
    public function execute(
        string $process,
        CarbonImmutable $from,
        CarbonImmutable $exclusiveTo,
        callable $source,
        callable $map,
        callable $isWithinRange,
        callable $promote,
        bool $dryRun = false,
        bool $allowEmpty = false,
        ?SpSyncManifest $manifest = null,
    ): array {
        $runId = (string) Str::uuid();
        $startedAt = microtime(true);
        $fetched = 0;
        $valid = 0;
        $rejected = 0;
        $phase = 'audit_initialization';
        $lockAcquired = false;
        $promotionCommitted = false;

        try {
            $this->runs->create(
                $runId,
                $process,
                $from->format('Y-m-d H:i:s'),
                $exclusiveTo->format('Y-m-d H:i:s'),
                $allowEmpty,
                $manifest,
            );

            if (! $dryRun) {
                $phase = 'lock';
                $this->periodLock->acquire($process, $from, $exclusiveTo);
                $lockAcquired = true;
            }

            $phase = 'extraction';
            $sequence = 0;
            $stagingBatch = [];

            foreach ($source() as $sourceRow) {
                $fetched++;
                $mapped = null;

                try {
                    $mapped = $map($sourceRow);
                } catch (\Throwable) {
                    // A malformed row invalidates the entire extraction.
                }

                if ($mapped === null || ! $isWithinRange($mapped)) {
                    $rejected++;

                    continue;
                }

                $valid++;
                $sequence++;
                $canonical = $this->canonicalPayload($mapped);
                $stagingBatch[] = [
                    'sequence' => $sequence,
                    'payload' => $mapped,
                    'row_checksum' => hash('sha256', $canonical),
                ];

                if (count($stagingBatch) >= self::BATCH_SIZE) {
                    $this->runs->stage($runId, $stagingBatch);
                    $stagingBatch = [];
                }
            }

            $this->runs->stage($runId, $stagingBatch);
            $actualChecksum = $this->runs->checksum($runId);
            $this->runs->recordExtraction(
                $runId,
                $fetched,
                $valid,
                $rejected,
                $actualChecksum,
                $this->durationMs($startedAt),
            );

            $phase = 'validation';

            if ($rejected > 0) {
                throw new SpSyncException(
                    'source_rows_rejected',
                    'El origen devolvió registros inválidos o fuera del periodo; no se realizó el reemplazo.',
                );
            }

            if ($dryRun && $manifest === null) {
                $this->runs->markValidated($runId, false, $this->durationMs($startedAt));
                $this->cleanupAfterSuccess($runId);

                return $this->result($runId);
            }

            if ($manifest === null) {
                throw new SpSyncException(
                    'source_manifest_missing',
                    'No existe un manifiesto autoritativo para verificar la completitud del origen; no se realizó el reemplazo.',
                );
            }

            if ($manifest->expectedCount !== $valid) {
                throw new SpSyncException(
                    'source_count_mismatch',
                    'El total recuperado no coincide con el manifiesto autoritativo; no se realizó el reemplazo.',
                );
            }

            if ($manifest->checksum() !== null && ! hash_equals($manifest->checksum(), $actualChecksum)) {
                throw new SpSyncException(
                    'source_checksum_mismatch',
                    'El checksum recuperado no coincide con el manifiesto autoritativo; no se realizó el reemplazo.',
                );
            }

            if ($valid === 0 && ! $allowEmpty) {
                throw new SpSyncException(
                    'empty_source_denied',
                    'El origen está vacío y no existe una autorización explícita para vaciar el periodo.',
                );
            }

            $this->runs->markValidated($runId, true, $this->durationMs($startedAt));

            if ($dryRun) {
                $this->cleanupAfterSuccess($runId);

                return $this->result($runId);
            }

            $phase = 'promotion';
            DB::transaction(function () use ($runId, $promote, $valid, $startedAt): void {
                $result = $promote($runId, $this->runs);

                if ($result['promoted'] !== $valid) {
                    throw new SpSyncException(
                        'promotion_count_mismatch',
                        'La promoción no insertó el total validado; se revirtió el reemplazo.',
                    );
                }

                $this->runs->markPromoted(
                    $runId,
                    $result['replaced'],
                    $result['promoted'],
                    $this->durationMs($startedAt),
                );
            }, 1);
            $promotionCommitted = true;

            $this->cleanupAfterSuccess($runId);

            return $this->result($runId);
        } catch (\Throwable $exception) {
            if ($promotionCommitted) {
                Log::error('SP sync post-promotion reporting failed.', [
                    'run_id' => $runId,
                    'process' => $process,
                    'exception_class' => $exception::class,
                ]);

                throw new SpSyncException(
                    'post_promotion_reporting_failed',
                    'La promoción fue confirmada, pero falló una operación posterior de reporte o limpieza.',
                    $exception,
                    $runId,
                );
            }

            $controlled = $exception instanceof SpSyncException
                ? $exception
                : $this->controlledException($phase, $exception);

            try {
                $this->runs->cleanup($runId);
                $this->runs->markFailed(
                    $runId,
                    $controlled->errorCode,
                    $controlled->getMessage(),
                    $fetched,
                    $valid,
                    $rejected,
                    $this->durationMs($startedAt),
                );
            } catch (\Throwable $auditException) {
                Log::error('SP sync audit update failed.', [
                    'run_id' => $runId,
                    'process' => $process,
                    'exception_class' => $auditException::class,
                ]);
            }

            Log::error('SP sync stopped without promotion.', [
                'run_id' => $runId,
                'process' => $process,
                'error_code' => $controlled->errorCode,
                'exception_class' => $exception::class,
            ]);

            throw new SpSyncException(
                $controlled->errorCode,
                $controlled->getMessage(),
                $controlled->getPrevious(),
                $runId,
            );
        } finally {
            if ($lockAcquired) {
                $this->periodLock->release();
            }
        }
    }

    private function canonicalPayload(array $payload): string
    {
        ksort($payload);

        return json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    private function controlledException(string $phase, \Throwable $previous): SpSyncException
    {
        return match ($phase) {
            'audit_initialization' => new SpSyncException('audit_storage_unavailable', 'No se pudo inicializar la auditoría local; no se consultó ni modificó el periodo.', $previous),
            'lock' => new SpSyncException('lock_failed', 'No se pudo adquirir el bloqueo del periodo.', $previous),
            'extraction' => new SpSyncException('source_read_failed', 'No se pudo completar la lectura del origen.', $previous),
            'validation' => new SpSyncException('source_validation_failed', 'No se pudo validar la extracción.', $previous),
            'promotion' => new SpSyncException('promotion_failed', 'Falló la promoción local y se revirtió el reemplazo.', $previous),
            default => new SpSyncException('sync_failed', 'La sincronización se detuvo sin modificar el periodo.', $previous),
        };
    }

    private function cleanupAfterSuccess(string $runId): void
    {
        try {
            $this->runs->cleanup($runId);
        } catch (\Throwable $exception) {
            try {
                $this->runs->markCleanupPending($runId);
            } catch (\Throwable $auditException) {
                Log::error('SP sync cleanup status update failed.', [
                    'run_id' => $runId,
                    'exception_class' => $auditException::class,
                ]);
            }

            Log::warning('SP sync staging cleanup pending.', [
                'run_id' => $runId,
                'exception_class' => $exception::class,
            ]);
        }
    }

    /** @return array<string,mixed> */
    private function result(string $runId): array
    {
        return $this->runs->stats($runId) ?? throw new \RuntimeException('No se encontró la ejecución de sincronización.');
    }

    private function durationMs(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }
}
