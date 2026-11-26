<?php

namespace App\Console\Commands;

use App\Services\Cargas\LlamadasSpService;
use App\Services\Cargas\SpSync\SpSyncException;
use App\Services\Cargas\SpSync\SpSyncManifest;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SyncLlamadasSpHourly extends Command
{
    protected $signature = 'llamadas:sync-sp-hourly
                            {--from= : Inicio inclusivo (YYYY-MM-DD HH:MM:SS)}
                            {--to= : Fin exclusivo (YYYY-MM-DD HH:MM:SS)}
                            {--dry-run : Consulta y valida sin borrar ni insertar}
                            {--expected-count= : Total autoritativo esperado por cada intervalo diario}
                            {--expected-checksum= : SHA-256 autoritativo opcional (solo para un intervalo)}
                            {--manifest-reference= : Referencia auditable del manifiesto autoritativo}
                            {--allow-empty : Autoriza un reemplazo vacío junto con --confirm-empty=ELIMINAR-SIN-ORIGEN}
                            {--confirm-empty= : Confirmación literal requerida para --allow-empty}';

    protected $description = 'Sincroniza llamadas del discador desde sp_gestiones_nc por intervalos diarios idempotentes.';

    public function handle(LlamadasSpService $llamadas): int
    {
        try {
            [$from, $to] = $this->range($llamadas);
            $manifest = SpSyncManifest::fromInputs(
                $this->option('expected-count'),
                $this->option('manifest-reference'),
                $this->option('expected-checksum'),
            );
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $allowEmpty = $this->confirmedEmptyReplacement();
        $slices = $this->dailySlices($from, $to);
        $count = count($slices);
        $failed = false;

        if ($this->option('allow-empty') && ! $allowEmpty) {
            $this->error('Para permitir un reemplazo vacío debe indicar --allow-empty --confirm-empty=ELIMINAR-SIN-ORIGEN.');

            return self::INVALID;
        }

        if (count($slices) > 1 && $manifest !== null) {
            $this->error('Un manifiesto corresponde a un único intervalo. Ejecute rangos de varios días por separado.');

            return self::INVALID;
        }

        if ($dryRun) {
            $this->warn('DRY RUN: no se eliminarán ni insertarán llamadas.');
        }

        foreach ($slices as $index => [$sliceFrom, $sliceTo]) {
            try {
                $stats = $llamadas->sync(
                    $sliceFrom->format('Y-m-d H:i:s'),
                    $sliceTo->format('Y-m-d H:i:s'),
                    $dryRun,
                    $allowEmpty,
                    $manifest,
                );
                $prefix = sprintf('[%02d/%02d] %s', $index + 1, $count, $sliceFrom->toDateString());
                $this->info("{$prefix} -> ejecución {$stats['run_id']}; obtenidos: {$stats['obtenidos']}; válidos: {$stats['validos']}; rechazados: {$stats['rechazados']}; insertados: {$stats['insertados']}; reemplazados: {$stats['reemplazados']}; estado: {$stats['estado']}; {$stats['tiempo']} s");
                $this->line("Checksum sp-sync-sha256-v1: {$stats['checksum']}");
            } catch (\Throwable $e) {
                $failed = true;
                $this->error(sprintf('[%02d/%02d] %s -> falló: %s', $index + 1, $count, $sliceFrom->toDateString(), $e->getMessage()));
                if ($e instanceof SpSyncException && $e->runId !== null) {
                    $this->line("Ejecución: {$e->runId}");
                }
                Log::error('Llamadas SP sync failed.', [
                    'from' => $sliceFrom->format('Y-m-d H:i:s'),
                    'to' => $sliceTo->format('Y-m-d H:i:s'),
                    'run_id' => $e instanceof SpSyncException ? $e->runId : null,
                    'error_code' => $e instanceof SpSyncException ? $e->errorCode : 'command_failed',
                    'exception_class' => $e::class,
                ]);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(LlamadasSpService $llamadas): array
    {
        $from = $this->option('from');
        $to = $this->option('to');

        if (($from === null) !== ($to === null)) {
            throw new \InvalidArgumentException('Debe indicar --from y --to juntos.');
        }

        if ($from === null) {
            $from = now('America/Lima')->startOfDay()->format('Y-m-d H:i:s');
            $to = now('America/Lima')->startOfDay()->addDay()->format('Y-m-d H:i:s');
        }

        return $llamadas->validatedRange((string) $from, (string) $to);
    }

    /** @return array<int, array{0: CarbonImmutable, 1: CarbonImmutable}> */
    private function dailySlices(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $slices = [];
        $cursor = $from;

        while ($cursor->lessThan($to)) {
            $next = $cursor->startOfDay()->addDay();
            $sliceTo = $next->lessThan($to) ? $next : $to;
            $slices[] = [$cursor, $sliceTo];
            $cursor = $sliceTo;
        }

        return $slices;
    }

    private function confirmedEmptyReplacement(): bool
    {
        return (bool) $this->option('allow-empty')
            && $this->option('confirm-empty') === 'ELIMINAR-SIN-ORIGEN';
    }
}
