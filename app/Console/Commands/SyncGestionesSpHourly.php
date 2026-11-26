<?php

namespace App\Console\Commands;

use App\Exports\ReporteImpulseXlsxFastExport;
use App\Mail\ReporteGestionesImpulseMail;
use App\Services\Cargas\GestionesSpService;
use App\Services\Cargas\SpSync\SpSyncException;
use App\Services\Cargas\SpSync\SpSyncManifest;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SyncGestionesSpHourly extends Command
{
    protected $signature = 'gestiones:sync-sp-hourly
                            {--from= : Fecha inicial inclusiva (YYYY-MM-DD)}
                            {--to= : Fecha final inclusiva (YYYY-MM-DD)}
                            {--dry-run : Lee y valida el SP sin modificar registros locales}
                            {--send-mail : Envía el correo diario después de sincronizar exitosamente el día actual}
                            {--expected-count= : Total autoritativo de filas esperado para el rango}
                            {--expected-checksum= : SHA-256 autoritativo opcional (algoritmo sp-sync-sha256-v1)}
                            {--manifest-reference= : Referencia auditable del manifiesto autoritativo}
                            {--allow-empty : Autoriza un reemplazo vacío junto con --confirm-empty=ELIMINAR-SIN-ORIGEN}
                            {--confirm-empty= : Confirmación literal requerida para --allow-empty}';

    protected $description = 'Sincroniza gestiones del SP de forma transaccional y conserva el periodo local ante cualquier fallo.';

    public function handle(GestionesSpService $gestiones): int
    {
        $tz = 'America/Lima';
        $today = now($tz)->toDateString();

        try {
            [$from, $to] = $this->range($gestiones, $today);
            $manifest = SpSyncManifest::fromInputs(
                $this->option('expected-count'),
                $this->option('manifest-reference'),
                $this->option('expected-checksum'),
            );
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $allowEmpty = $this->confirmedEmptyReplacement();

        if ($this->option('allow-empty') && ! $allowEmpty) {
            $this->error('Para permitir un reemplazo vacío debe indicar --allow-empty --confirm-empty=ELIMINAR-SIN-ORIGEN.');

            return self::INVALID;
        }

        if ($this->option('send-mail') && ($from !== $today || $to !== $today)) {
            $this->error('El correo diario solo se puede enviar al sincronizar exclusivamente el día actual.');

            return self::INVALID;
        }

        $this->info("Sincronizando gestiones: {$from} a {$to} (inclusive).");
        if ($dryRun) {
            $this->warn('DRY RUN: no se eliminarán ni insertarán gestiones.');
        }

        try {
            $stats = $gestiones->sync($from, $to, $dryRun, $allowEmpty, $manifest);
        } catch (\Throwable $exception) {
            $this->error('La sincronización falló; el periodo local original permanece intacto.');
            $this->error($exception->getMessage());
            if ($exception instanceof SpSyncException && $exception->runId !== null) {
                $this->line("Ejecución: {$exception->runId}");
            }
            Log::error('Gestiones hourly sync command failed.', [
                'from' => $from,
                'to' => $to,
                'run_id' => $exception instanceof SpSyncException ? $exception->runId : null,
                'error_code' => $exception instanceof SpSyncException ? $exception->errorCode : 'command_failed',
                'exception_class' => $exception::class,
            ]);

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Ejecución: %s; recuperadas: %d; válidas: %d; rechazadas: %d; insertadas: %d; reemplazadas: %d; estado: %s; tiempo: %s s.',
            $stats['run_id'],
            $stats['recuperados'],
            $stats['validos'],
            $stats['rechazados'],
            $stats['insertados'],
            $stats['reemplazados'],
            $stats['estado'],
            $stats['tiempo'],
        ));
        $this->line("Checksum sp-sync-sha256-v1: {$stats['checksum']}");
        Log::info('Gestiones SP sync completed.', array_merge($stats, ['dry_run' => $dryRun, 'allow_empty' => $allowEmpty]));

        if (! $dryRun && $this->option('send-mail')) {
            $this->sendDailyMail($today, $tz, $stats['reemplazados'], $stats['insertados']);
        }

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: string} */
    private function range(GestionesSpService $gestiones, string $today): array
    {
        $from = $this->option('from');
        $to = $this->option('to');

        if (($from === null) !== ($to === null)) {
            throw new \InvalidArgumentException('Debe indicar --from y --to juntos.');
        }

        $from = $from ?? $today;
        $to = $to ?? $today;
        [$fromDate, $toDate] = $gestiones->validatedRange((string) $from, (string) $to);

        return [$fromDate->toDateString(), $toDate->toDateString()];
    }

    private function confirmedEmptyReplacement(): bool
    {
        return (bool) $this->option('allow-empty')
            && $this->option('confirm-empty') === 'ELIMINAR-SIN-ORIGEN';
    }

    private function sendDailyMail(string $today, string $tz, int $deleted, int $inserted): void
    {
        $to = config('mailing.impulsego_to', []);

        if (empty($to)) {
            $this->warn('IMPULSEGO_MAIL_TO vacío (config). No se envía correo.');

            return;
        }

        try {
            $diaNombre = Carbon::parse($today, $tz)->format('Ymd');
            $fechaTexto = Carbon::parse($today, $tz)->format('d/m/Y');
            $file2 = "Gestiones Cartera Propia - 2 Escall {$diaNombre}.xlsx";
            $file3 = "Gestiones Cartera Propia - 3 Escall {$diaNombre}.xlsx";
            $bin2 = (new ReporteImpulseXlsxFastExport)->forRange($today, $today, 2)->toBinary();
            $bin3 = (new ReporteImpulseXlsxFastExport)->forRange($today, $today, 3)->toBinary();

            Mail::to($to)->send(new ReporteGestionesImpulseMail(
                fechaTexto: $fechaTexto,
                filename2: $file2,
                filename3: $file3,
                data2: $bin2,
                data3: $bin3,
            ));

            $this->info('Email IMPULSE enviado a '.implode(', ', $to).". Reemplazadas: {$deleted}; insertadas: {$inserted}.");
        } catch (\Throwable $exception) {
            $this->error('Falló el envío del correo: '.$exception->getMessage());
            Log::error('Impulse mail failed', ['exception' => $exception]);
        }
    }
}
