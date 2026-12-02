<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ResolvesSpSyncPolicy;
use App\Exports\ReporteImpulseXlsxFastExport;
use App\Mail\ReporteGestionesImpulseMail;
use App\Services\Cargas\GestionesSpService;
use App\Services\Cargas\SpSync\SpSyncException;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SyncGestionesSpHourly extends Command
{
    use ResolvesSpSyncPolicy;

    protected $signature = 'gestiones:sync-sp-hourly
                            {--from= : Fecha inicial inclusiva (YYYY-MM-DD)}
                            {--to= : Fecha final inclusiva (YYYY-MM-DD)}
                            {--dry-run : Lee y valida el SP sin modificar registros locales}
                            {--send-mail : Envía el correo diario después de sincronizar exitosamente el día actual}
                            {--retry-mail : Reintenta manualmente un envío diario ambiguo o fallido}
                            {--confirm-retry-mail= : Confirmación literal REENVIAR-CORREO}
                            {--mode= : Política manifest u operational; por defecto usa SP_SYNC_MODE}
                            {--expected-count= : Total autoritativo de filas esperado para el rango}
                            {--expected-checksum= : SHA-256 autoritativo opcional (algoritmo sp-sync-sha256-v1)}
                            {--manifest-reference= : Referencia auditable del manifiesto autoritativo}
                            {--allow-empty : Autoriza un reemplazo vacío junto con --confirm-empty=ELIMINAR-SIN-ORIGEN}
                            {--confirm-empty= : Confirmación literal requerida para --allow-empty}
                            {--allow-source-loss : Autoriza cambios que eliminan o modifican filas locales en modo operational}
                            {--confirm-source-loss= : Confirmación literal REEMPLAZAR-CON-PERDIDAS}
                            {--change-reference= : Ticket o referencia técnica auditable para la autorización}';

    protected $description = 'Sincroniza gestiones del SP de forma transaccional y conserva el periodo local ante cualquier fallo.';

    public function handle(GestionesSpService $gestiones): int
    {
        $tz = 'America/Lima';
        $today = now($tz)->toDateString();

        try {
            [$from, $to] = $this->range($gestiones, $today);
            [$policy, $manifest] = $this->resolveSyncPolicy();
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

        if ($this->option('retry-mail') && ! $this->option('send-mail')) {
            $this->error('--retry-mail requiere --send-mail.');

            return self::INVALID;
        }
        if ($this->option('retry-mail') && $this->option('confirm-retry-mail') !== 'REENVIAR-CORREO') {
            $this->error('El reintento manual requiere --retry-mail --confirm-retry-mail=REENVIAR-CORREO.');

            return self::INVALID;
        }
        if (! $this->option('retry-mail') && $this->option('confirm-retry-mail') !== null) {
            $this->error('--confirm-retry-mail requiere --retry-mail.');

            return self::INVALID;
        }

        $this->info("Sincronizando gestiones: {$from} a {$to} (inclusive).");
        if ($dryRun) {
            $this->warn('DRY RUN: no se eliminarán ni insertarán gestiones.');
        }

        try {
            $stats = $gestiones->sync($from, $to, $dryRun, $allowEmpty, $manifest, $policy);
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
        $this->line("Modo: {$stats['modo']}; manifiesto verificado: ".($stats['manifiesto_verificado'] ? 'sí' : 'no')."; locales: {$stats['locales']}; faltantes: {$stats['faltantes']}; nuevos: {$stats['nuevos']}");
        if ($stats['snapshot_id'] !== null) {
            $this->line("Snapshot recuperable: {$stats['snapshot_id']}");
        }
        Log::info('Gestiones SP sync completed.', array_merge($stats, ['dry_run' => $dryRun, 'allow_empty' => $allowEmpty]));

        if (! $dryRun && $this->option('send-mail')) {
            if (! $this->sendDailyMail($today, $tz, $stats['reemplazados'], $stats['insertados'], $stats['run_id'])) {
                return self::FAILURE;
            }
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

    private function sendDailyMail(string $today, string $tz, int $deleted, int $inserted, string $runId): bool
    {
        $to = config('mailing.impulsego_to', []);

        if (empty($to)) {
            $this->warn('IMPULSEGO_MAIL_TO vacío (config). No se envía correo.');

            return true;
        }

        $now = now();
        $claimed = DB::table('sp_sync_report_deliveries')->insertOrIgnore([
            'report_date' => $today,
            'sync_run_id' => $runId,
            'status' => 'sending',
            'attempts' => 1,
            'last_attempt_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($claimed === 0) {
            $delivery = DB::table('sp_sync_report_deliveries')->where('report_date', $today)->first();
            if ($delivery !== null && $delivery->status === 'sent') {
                $this->warn("El reporte {$today} ya fue reservado o enviado; no se genera un correo duplicado.");

                return true;
            }

            $manualRetry = (bool) $this->option('retry-mail')
                && $this->option('confirm-retry-mail') === 'REENVIAR-CORREO';

            if (! $manualRetry) {
                $timeout = max(15, (int) config('sp_sync.report_claim_timeout_minutes', 120));
                $this->error("El envío anterior quedó {$delivery->status}. Revise al destinatario y, si corresponde, reintente manualmente; una reserva sending mayor a {$timeout} minutos sigue siendo ambigua.");

                return false;
            }

            $claimed = DB::table('sp_sync_report_deliveries')
                ->where('report_date', $today)
                ->whereIn('status', ['failed', 'sending'])
                ->update([
                    'sync_run_id' => $runId,
                    'status' => 'sending',
                    'error_code' => null,
                    'attempts' => DB::raw('attempts + 1'),
                    'last_attempt_at' => $now,
                    'manual_retry_authorized' => true,
                    'updated_at' => $now,
                ]);

            if ($claimed === 0) {
                $this->warn("El reporte {$today} ya fue reservado por otra ejecución; no se genera un correo duplicado.");

                return true;
            }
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

            DB::table('sp_sync_report_deliveries')->where('report_date', $today)->update([
                'status' => 'sent',
                'sent_at' => now(),
                'updated_at' => now(),
            ]);

            $this->info('Email IMPULSE enviado a '.implode(', ', $to).". Reemplazadas: {$deleted}; insertadas: {$inserted}.");

            return true;
        } catch (\Throwable $exception) {
            DB::table('sp_sync_report_deliveries')->where('report_date', $today)->update([
                'status' => 'failed',
                'error_code' => 'mail_send_failed',
                'updated_at' => now(),
            ]);
            $this->error('Falló el envío del correo: '.$exception->getMessage());
            Log::error('Impulse mail failed', ['run_id' => $runId, 'exception_class' => $exception::class]);

            return false;
        }
    }
}
