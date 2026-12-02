<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    protected function schedule(Schedule $schedule): void
    {
        $tz = 'America/Lima';
        $syncMode = (string) config('sp_sync.mode', 'manifest');

        // Cada hora (minuto 0), EXCEPTO a las 19:00
        $schedule->command('gestiones:sync-sp-hourly', ['--mode' => $syncMode])
            ->hourlyAt(0)
            ->timezone($tz)
            ->when(fn () => now()->timezone($tz)->hour !== 19)
            ->name('gestiones_sync_hourly')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/gestiones_sync.log'));

        // Cada hora, excepto las 19:00: el flujo diario sincroniza antes de enviar el correo.
        $schedule->command('llamadas:sync-sp-hourly', ['--mode' => $syncMode])
            ->hourlyAt(0)
            ->timezone($tz)
            ->when(fn () => now()->timezone($tz)->hour !== 19)
            ->name('llamadas_sync_hourly')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/llamadas_sync.log'));

        // Lunes a sábado 19:00: llamadas -> gestiones manuales -> un único correo.
        $schedule->command('gestiones:sync-daily-report', ['--mode' => $syncMode])
            ->cron('0 19 * * 1-6') // 19:00, Lun-Sab (más seguro que days())
            ->timezone($tz)
            ->name('gestiones_sync_daily_mail')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/gestiones_sync.log'));

        // El payload personal de snapshots vencidos se depura; la auditoría permanece.
        $schedule->command('sp-sync:snapshots-prune')
            ->dailyAt('03:30')
            ->timezone($tz)
            ->name('sp_sync_snapshots_prune')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/gestiones_sync.log'));

        // Cada sábado 19:30: reporte semanal KP INVEST
        $schedule->command('gestiones:mail-kpinvest-weekly')
            ->weeklyOn(6, '19:30') // 6 = sábado
            ->timezone($tz)
            ->name('gestiones_kpinvest_weekly_mail')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/gestiones_sync.log'));

        // Subir RPT_GESTIONES a Drive (Lun-Sab) después del correo (recomendado 19:15)
        $schedule->command('drive:rpt-gestiones-upload')
            ->cron('30 19 * * 1-6') // 19:30, Lun-Sab
            ->timezone($tz)
            ->name('drive_rpt_gestiones_upload')
            ->withoutOverlapping()
            ->appendOutputTo(storage_path('logs/rpt_gestiones_drive.log'));
    }

    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');
        require base_path('routes/console.php');
    }
}
