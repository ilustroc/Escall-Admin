<?php

namespace Tests\Feature;

use App\Console\Kernel;
use App\Mail\ReporteGestionesImpulseMail;
use App\Services\Cargas\GestionesSpService;
use App\Services\Cargas\LlamadasSpService;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SpSyncAutomationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 19:00:00');
        config()->set('sp_sync.mode', 'operational');
        config()->set('sp_sync.operational_enabled', true);
        config()->set('sp_sync.read_attempts', 1);
        config()->set('sp_sync.retry_delay_ms', 0);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_historical_calls_command_splits_operational_backfill_into_daily_audited_runs(): void
    {
        $ranges = [];
        app()->instance(LlamadasSpService::class, new LlamadasSpService(
            function (string $from, string $to) use (&$ranges): iterable {
                $ranges[] = [$from, $to];

                return [$this->callRow($from)];
            },
        ));

        $this->artisan('llamadas:sync-sp-hourly', [
            '--from' => '2026-11-26 00:00:00',
            '--to' => '2026-11-28 00:00:00',
            '--mode' => 'operational',
        ])->assertExitCode(0);

        $this->assertSame([
            ['2026-11-26 00:00:00', '2026-11-27 00:00:00'],
            ['2026-11-27 00:00:00', '2026-11-28 00:00:00'],
        ], $ranges);
        $this->assertDatabaseCount('llamadas', 2);
        $this->assertSame(2, DB::table('sp_sync_runs')->where('process', 'llamadas')->where('sync_mode', 'operational')->count());
    }

    public function test_daily_flow_sends_once_only_after_both_operational_syncs_succeed(): void
    {
        Mail::fake();
        config()->set('mailing.impulsego_to', ['audit@example.test']);
        app()->instance(LlamadasSpService::class, new LlamadasSpService(fn (): iterable => [
            $this->callRow('2026-12-02 09:00:00'),
        ]));
        app()->instance(GestionesSpService::class, new GestionesSpService(fn (): iterable => [
            $this->managementRow('2026-12-02', 'today'),
        ]));

        $this->artisan('gestiones:sync-daily-report', ['--mode' => 'operational'])->assertExitCode(0);
        $this->artisan('gestiones:sync-daily-report', ['--mode' => 'operational'])->assertExitCode(0);

        Mail::assertSent(ReporteGestionesImpulseMail::class, 1);
        $this->assertDatabaseHas('sp_sync_report_deliveries', [
            'report_date' => '2026-12-02',
            'status' => 'sent',
        ]);
        $this->assertSame(0, DB::table('sp_sync_runs')->where('error_code', 'source_manifest_missing')->count());
    }

    public function test_daily_flow_does_not_sync_managements_or_send_mail_when_calls_fail(): void
    {
        Mail::fake();
        config()->set('mailing.impulsego_to', ['audit@example.test']);
        $managementSourceRead = false;
        app()->instance(LlamadasSpService::class, new LlamadasSpService(
            fn (): iterable => throw new \RuntimeException('Gesthor unavailable'),
        ));
        app()->instance(GestionesSpService::class, new GestionesSpService(
            function () use (&$managementSourceRead): iterable {
                $managementSourceRead = true;

                return [$this->managementRow('2026-12-02', 'today')];
            },
        ));

        $this->artisan('gestiones:sync-daily-report', ['--mode' => 'operational'])->assertExitCode(1);

        $this->assertFalse($managementSourceRead);
        Mail::assertNothingSent();
        $this->assertDatabaseCount('sp_sync_report_deliveries', 0);
    }

    public function test_scheduler_keeps_frequencies_and_passes_the_configured_mode_explicitly(): void
    {
        $schedule = new Schedule(app());
        $method = new \ReflectionMethod(Kernel::class, 'schedule');
        $method->setAccessible(true);
        $method->invoke(app(Kernel::class), $schedule);
        $events = collect($schedule->events());

        $gestiones = $events->first(fn ($event) => str_contains($event->command, 'gestiones:sync-sp-hourly'));
        $llamadas = $events->first(fn ($event) => str_contains($event->command, 'llamadas:sync-sp-hourly'));
        $daily = $events->first(fn ($event) => str_contains($event->command, 'gestiones:sync-daily-report'));

        $this->assertSame('0 * * * *', $gestiones->expression);
        $this->assertSame('0 * * * *', $llamadas->expression);
        $this->assertSame('0 19 * * 1-6', $daily->expression);
        $this->assertStringContainsString('--mode="operational"', $gestiones->command);
        $this->assertStringContainsString('--mode="operational"', $llamadas->command);
        $this->assertStringContainsString('--mode="operational"', $daily->command);
        $this->assertTrue($gestiones->withoutOverlapping);
        $this->assertTrue($llamadas->withoutOverlapping);
        $this->assertTrue($daily->withoutOverlapping);
    }

    /** @return array<string,mixed> */
    private function callRow(string $date): array
    {
        return [
            'Fecha Gestión' => $date,
            'fecha_inicio' => $date,
            'fecha_final' => $date,
            'documento' => str_replace(['-', ' ', ':'], '', $date),
            'telefono' => '999999999',
            'resultado' => 'BUZON',
            'tipo_gestion' => 'NO CONTACTO',
            'usuario' => 'MARCADOR',
        ];
    }

    /** @return array<string,mixed> */
    private function managementRow(string $date, string $dni): array
    {
        return [
            'FECHA GESTION' => $date,
            'DNI' => $dni,
            'STATUS' => 'CONTACTO',
            'TIPIFICACION' => 'PPC',
            'NOMBRE' => 'Agente',
        ];
    }
}
