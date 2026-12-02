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
     * @param  (callable(string,SpSyncRunStore,bool):int)|null  $stageLocal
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
        ?SpSyncPolicy $policy = null,
        ?callable $stageLocal = null,
    ): array {
        return $this->runs->withoutQueryRecording(function () use (
            $process,
            $from,
            $exclusiveTo,
            $source,
            $map,
            $isWithinRange,
            $promote,
            $dryRun,
            $allowEmpty,
            $manifest,
            $policy,
            $stageLocal,
        ): array {
            return $this->executeWithSuppressedLogs(
                $process,
                $from,
                $exclusiveTo,
                $source,
                $map,
                $isWithinRange,
                $promote,
                $dryRun,
                $allowEmpty,
                $manifest,
                $policy,
                $stageLocal,
            );
        });
    }

    /**
     * @param  callable():iterable<array<string,mixed>>  $source
     * @param  callable(array<string,mixed>):?array<string,mixed>  $map
     * @param  callable(array<string,mixed>):bool  $isWithinRange
     * @param  callable(string,SpSyncRunStore):array{replaced:int,promoted:int}  $promote
     * @param  (callable(string,SpSyncRunStore,bool):int)|null  $stageLocal
     * @return array<string,mixed>
     */
    private function executeWithSuppressedLogs(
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
        ?SpSyncPolicy $policy = null,
        ?callable $stageLocal = null,
    ): array {
        $policy ??= SpSyncPolicy::manifest();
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
                $policy,
                $dryRun,
            );

            $phase = 'policy';
            $this->validatePolicy($policy, $manifest, $stageLocal);

            if (! $dryRun) {
                $phase = 'lock';
                $this->periodLock->acquire($process, $from, $exclusiveTo);
                $lockAcquired = true;
            }

            $phase = 'extraction';
            [$fetched, $valid, $rejected] = $this->extractWithRetries(
                $runId,
                $source,
                $map,
                $isWithinRange,
            );

            $actualChecksum = $this->runs->checksum($runId);
            $this->runs->recordExtraction($runId, $fetched, $valid, $rejected, $actualChecksum, $this->durationMs($startedAt));
            $phase = 'validation';

            if ($rejected > 0) {
                throw new SpSyncException(
                    'source_rows_rejected',
                    'El origen devolvió registros inválidos o fuera del periodo; no se realizó el reemplazo.',
                );
            }

            if ($policy->mode === SpSyncPolicy::OPERATIONAL) {
                $phase = $dryRun ? 'validation' : 'promotion';
                $this->executeOperational(
                    $runId,
                    $process,
                    $from,
                    $exclusiveTo,
                    $valid,
                    $actualChecksum,
                    $promote,
                    $stageLocal,
                    $policy,
                    $dryRun,
                    $startedAt,
                );
                $promotionCommitted = ! $dryRun;
            } else {
                if ($dryRun && $manifest === null) {
                    $this->runs->markValidated($runId, false, $this->durationMs($startedAt));
                } else {
                    $this->validateManifest($manifest, $valid, $actualChecksum, $allowEmpty);
                    $this->runs->markValidated($runId, true, $this->durationMs($startedAt));

                    if (! $dryRun) {
                        $phase = 'promotion';
                        DB::transaction(function () use ($runId, $promote, $valid, $startedAt): void {
                            $result = $promote($runId, $this->runs);
                            $this->assertPromotionCount($result['promoted'], $valid);
                            $this->runs->markPromoted($runId, $result['replaced'], $result['promoted'], $this->durationMs($startedAt));
                        }, 1);
                        $promotionCommitted = true;
                    }
                }
            }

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

            $controlled = $exception instanceof SpSyncException ? $exception : $this->controlledException($phase, $exception);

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

            throw new SpSyncException($controlled->errorCode, $controlled->getMessage(), $controlled->getPrevious(), $runId);
        } finally {
            if ($lockAcquired) {
                $this->periodLock->release();
            }
        }
    }

    /**
     * @param  callable():iterable<array<string,mixed>>  $source
     * @param  callable(array<string,mixed>):?array<string,mixed>  $map
     * @param  callable(array<string,mixed>):bool  $isWithinRange
     * @return array{0:int,1:int,2:int}
     */
    private function extractWithRetries(string $runId, callable $source, callable $map, callable $isWithinRange): array
    {
        $attempts = max(1, min(10, (int) config('sp_sync.read_attempts', 3)));
        $delayMs = max(0, min(60000, (int) config('sp_sync.retry_delay_ms', 1000)));

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $this->runs->cleanupSource($runId);
            $this->runs->recordSourceAttempt($runId, $attempt);
            $fetched = 0;
            $valid = 0;
            $rejected = 0;
            $sequence = 0;
            $stagingBatch = [];

            try {
                foreach ($source() as $sourceRow) {
                    $fetched++;
                    $mapped = null;

                    try {
                        $mapped = $map($sourceRow);
                    } catch (\Throwable) {
                        // Any malformed row invalidates the complete extraction.
                    }

                    if ($mapped === null || ! $isWithinRange($mapped)) {
                        $rejected++;

                        continue;
                    }

                    $valid++;
                    $sequence++;
                    $stagingBatch[] = [
                        'sequence' => $sequence,
                        'payload' => $mapped,
                        'row_checksum' => $this->runs->rowChecksum($mapped),
                    ];

                    if (count($stagingBatch) >= self::BATCH_SIZE) {
                        $this->runs->stage($runId, $stagingBatch);
                        $stagingBatch = [];
                    }
                }

                $this->runs->stage($runId, $stagingBatch);

                return [$fetched, $valid, $rejected];
            } catch (\Throwable $exception) {
                $this->runs->cleanupSource($runId);

                if ($attempt === $attempts) {
                    throw $exception;
                }

                Log::warning('SP source read failed; retrying complete extraction.', [
                    'run_id' => $runId,
                    'attempt' => $attempt,
                    'max_attempts' => $attempts,
                    'exception_class' => $exception::class,
                ]);

                if ($delayMs > 0) {
                    usleep($delayMs * 1000);
                }
            }
        }

        throw new \LogicException('No se ejecutó ningún intento de lectura.');
    }

    /** @param (callable(string,SpSyncRunStore,bool):int)|null $stageLocal */
    private function executeOperational(
        string $runId,
        string $process,
        CarbonImmutable $from,
        CarbonImmutable $exclusiveTo,
        int $valid,
        string $actualChecksum,
        callable $promote,
        ?callable $stageLocal,
        SpSyncPolicy $policy,
        bool $dryRun,
        float $startedAt,
    ): void {
        if ($stageLocal === null) {
            throw new \LogicException('El modo operational requiere staging local.');
        }

        $localCount = $stageLocal($runId, $this->runs, false);
        [$localChecksum, $missing, $added] = $this->assessOperational($runId, $localCount);
        $this->assertOperationalSafety($valid, $localCount, $missing, $policy);
        $this->runs->markValidated($runId, false, $this->durationMs($startedAt));

        if ($dryRun) {
            return;
        }

        DB::transaction(function () use (
            $runId,
            $process,
            $from,
            $exclusiveTo,
            $valid,
            $actualChecksum,
            $promote,
            $stageLocal,
            $policy,
            $startedAt,
        ): void {
            $this->runs->cleanupLocal($runId);
            $localCount = $stageLocal($runId, $this->runs, true);
            [$localChecksum, $missing] = $this->assessOperational($runId, $localCount);
            $this->assertOperationalSafety($valid, $localCount, $missing, $policy);

            if ($valid === $localCount && hash_equals($actualChecksum, $localChecksum)) {
                $this->runs->markNoChanges($runId, $this->durationMs($startedAt));

                return;
            }

            $snapshotId = $this->runs->createSnapshot(
                $runId,
                $process,
                $from->format('Y-m-d H:i:s'),
                $exclusiveTo->format('Y-m-d H:i:s'),
                $localCount,
                $localChecksum,
            );
            $result = $promote($runId, $this->runs);
            $this->assertPromotionCount($result['promoted'], $valid);
            $this->runs->markPromoted(
                $runId,
                $result['replaced'],
                $result['promoted'],
                $this->durationMs($startedAt),
                false,
                $snapshotId,
            );
        }, 1);
    }

    /** @return array{0:string,1:int,2:int} */
    private function assessOperational(string $runId, int $localCount): array
    {
        $localChecksum = $this->runs->localChecksum($runId);
        $difference = $this->runs->multiplicityDifference($runId);
        $this->runs->recordOperationalAssessment(
            $runId,
            $localCount,
            $localChecksum,
            $difference['missing'],
            $difference['added'],
        );

        return [$localChecksum, $difference['missing'], $difference['added']];
    }

    private function assertOperationalSafety(int $sourceCount, int $localCount, int $missing, SpSyncPolicy $policy): void
    {
        if ($sourceCount === 0 && $localCount > 0) {
            throw new SpSyncException(
                'operational_empty_source_with_local_data',
                'El origen devolvió cero registros y el periodo local contiene datos; se conservaron los registros existentes.',
            );
        }

        if (($sourceCount < $localCount || $missing > 0) && ! $policy->allowSourceLoss) {
            throw new SpSyncException(
                'operational_source_loss_detected',
                'La extracción omite filas locales o reduce su multiplicidad; se requiere revisión y autorización manual auditada.',
            );
        }
    }

    /** @param (callable(string,SpSyncRunStore,bool):int)|null $stageLocal */
    private function validatePolicy(SpSyncPolicy $policy, ?SpSyncManifest $manifest, ?callable $stageLocal): void
    {
        if ($policy->mode === SpSyncPolicy::OPERATIONAL) {
            if (! (bool) config('sp_sync.operational_enabled', false)) {
                throw new SpSyncException('operational_mode_disabled', 'La sincronización operational sin manifiesto no está habilitada en la configuración.');
            }

            if ($manifest !== null) {
                throw new SpSyncException('operational_manifest_conflict', 'No se puede combinar el modo operational con un manifiesto autoritativo.');
            }

            if ($stageLocal === null) {
                throw new SpSyncException('operational_local_staging_missing', 'El proceso no implementa la comparación segura con el periodo local.');
            }
        }
    }

    private function validateManifest(?SpSyncManifest $manifest, int $valid, string $actualChecksum, bool $allowEmpty): void
    {
        if ($manifest === null) {
            throw new SpSyncException(
                'source_manifest_missing',
                'No existe un manifiesto autoritativo para verificar la completitud del origen; no se realizó el reemplazo.',
            );
        }

        if ($manifest->expectedCount !== $valid) {
            throw new SpSyncException('source_count_mismatch', 'El total recuperado no coincide con el manifiesto autoritativo; no se realizó el reemplazo.');
        }

        if ($manifest->checksum() !== null && ! hash_equals($manifest->checksum(), $actualChecksum)) {
            throw new SpSyncException('source_checksum_mismatch', 'El checksum recuperado no coincide con el manifiesto autoritativo; no se realizó el reemplazo.');
        }

        if ($valid === 0 && ! $allowEmpty) {
            throw new SpSyncException('empty_source_denied', 'El origen está vacío y no existe una autorización explícita para vaciar el periodo.');
        }
    }

    private function assertPromotionCount(int $promoted, int $valid): void
    {
        if ($promoted !== $valid) {
            throw new SpSyncException('promotion_count_mismatch', 'La promoción no insertó el total validado; se revirtió el reemplazo.');
        }
    }

    private function controlledException(string $phase, \Throwable $previous): SpSyncException
    {
        return match ($phase) {
            'audit_initialization' => new SpSyncException('audit_storage_unavailable', 'No se pudo inicializar la auditoría local; no se consultó ni modificó el periodo.', $previous),
            'policy' => new SpSyncException('sync_policy_invalid', 'La política de sincronización no es válida.', $previous),
            'lock' => new SpSyncException('lock_failed', 'No se pudo adquirir el bloqueo del periodo.', $previous),
            'extraction' => new SpSyncException('source_read_failed', 'No se pudo completar la lectura del origen tras los reintentos configurados.', $previous),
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
                Log::error('SP sync cleanup status update failed.', ['run_id' => $runId, 'exception_class' => $auditException::class]);
            }

            Log::warning('SP sync staging cleanup pending.', ['run_id' => $runId, 'exception_class' => $exception::class]);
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
