<?php

namespace Tests\Feature;

use App\Exports\ReporteKpInvestXlsxFastExport;
use App\Mail\ReporteGestionesKpInvestMail;
use App\Queries\Reportes\ReporteKpInvestQuery;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use OpenSpout\Reader\Common\Creator\ReaderFactory;
use Tests\TestCase;

class ReporteKpInvestAuditTest extends TestCase
{
    public function test_report_unifies_each_manual_and_dialer_event_without_multiplying_by_operations(): void
    {
        $this->insertCatalog('NO CONTESTA', 'NO CONTACTO', 'NO CONTESTAN');
        $this->insertCatalog('PROMESA DE PAGO', 'PROMESA DE PAGO', 'CONTACTO DIRECTO');
        $this->insertDataOperations('12345678', 4);

        foreach (range(1, 2) as $index) {
            $this->insertGestion('12345678', 'PROMESA DE PAGO', "2026-10-01 0{$index}:00:00");
        }
        foreach (range(1, 3) as $index) {
            $this->insertLlamada('12345678', 'NO CONTESTA', "2026-10-01 10:0{$index}:00");
        }

        $rows = app(ReporteKpInvestQuery::class)->builder('2026-10-01', '2026-10-01')->get();

        $this->assertCount(5, $rows);
        $this->assertSame(2, $rows->where('origen', 'MANUAL')->count());
        $this->assertSame(3, $rows->where('origen', 'DISCADOR')->count());
        $this->assertCount(5, $rows->map(fn ($row) => $row->origen.'-'.$row->evento_id)->unique());
        $this->assertSame('', $rows->first()->accion);
        $this->assertSame(5, app(ReporteKpInvestQuery::class)->count('2026-10-01', '2026-10-01'));
    }

    public function test_catalog_homologation_normalizes_spaces_and_line_breaks_but_preserves_catalog_text(): void
    {
        $this->insertCatalog("  BUZON DE VOZ\r\n", 'CASILLA DE VOZ', 'NO CONTESTAN');
        $this->insertDataOperations('12345678', 1);
        $this->insertGestion('12345678', " buzon de voz\n");

        $row = app(ReporteKpInvestQuery::class)->builder('2026-10-01', '2026-10-01')->first();

        $this->assertNotNull($row);
        $this->assertSame('CASILLA DE VOZ', $row->tipificacion);
        $this->assertSame('NO CONTESTAN', $row->estado);
    }

    public function test_short_and_unmapped_selected_values_are_excluded_and_reported_by_source(): void
    {
        $this->insertCatalog('NO CONTESTA', 'NO CONTACTO', 'NO CONTESTAN');
        $this->insertDataOperations('12345678', 1);
        $this->insertGestion('12345678', 'REN');
        $this->insertLlamada('12345678', 'TAT', '2026-10-01 10:00:00');
        $this->insertLlamada('12345678', 'ABANDONO', '2026-10-01 11:00:00', 'NO CONTACTO');
        $this->insertGestion('99999999', 'NO CONTESTA');

        $diagnostic = app(ReporteKpInvestQuery::class)->diagnostics('2026-10-01', '2026-10-01');

        $this->assertSame(['MANUAL' => 1, 'DISCADOR' => 2], $diagnostic['asignadas']);
        $this->assertSame(['MANUAL' => 1, 'DISCADOR' => 1], $diagnostic['excluidas_cortas']);
        $this->assertSame(['MANUAL' => 0, 'DISCADOR' => 1], $diagnostic['excluidas_sin_homologacion']);
        $this->assertSame(['MANUAL' => 1, 'DISCADOR' => 0], $diagnostic['excluidas_sin_asignacion']);
        $this->assertSame(0, $diagnostic['total_final']);
        $this->assertSame('ABANDONO', $diagnostic['pendientes_homologacion']->first()->tipificacion_original);
        $this->assertSame('DISCADOR', $diagnostic['pendientes_homologacion']->first()->origen);
    }

    public function test_buzon_dialer_alias_reuses_buzon_de_voz_catalog_homologation(): void
    {
        $this->insertCatalog('BUZON DE VOZ', 'CASILLA DE VOZ', 'NO CONTESTAN');
        $this->insertDataOperations('12345678', 2);
        $this->insertLlamada('12345678', 'BUZON', '2026-10-01 10:00:00', 'NO CONTESTA');

        $row = app(ReporteKpInvestQuery::class)->builder('2026-10-01', '2026-10-01')->sole();

        $this->assertSame('CASILLA DE VOZ', $row->tipificacion);
        $this->assertSame('NO CONTESTAN', $row->estado);
        $this->assertSame(1, app(ReporteKpInvestQuery::class)->count('2026-10-01', '2026-10-01'));
        $this->assertSame(2, $this->xlsxRowCount((new ReporteKpInvestXlsxFastExport)->forRange('2026-10-01', '2026-10-01')->toBinary()));
        $this->assertDatabaseHas('llamadas', ['resultado' => 'BUZON', 'tipo_gestion' => 'NO CONTESTA']);
    }

    public function test_abandono_remains_pending_and_is_not_exported_or_reclassified(): void
    {
        $this->insertCatalog('BUZON DE VOZ', 'CASILLA DE VOZ', 'NO CONTESTAN');
        $this->insertDataOperations('12345678', 3);
        $this->insertLlamada('12345678', 'ABANDONO', '2026-10-01 10:00:00', 'NO CONTACTO');

        $diagnostic = app(ReporteKpInvestQuery::class)->diagnostics('2026-10-01', '2026-10-01');

        $this->assertSame(0, app(ReporteKpInvestQuery::class)->count('2026-10-01', '2026-10-01'));
        $this->assertSame(['MANUAL' => 0, 'DISCADOR' => 0], $diagnostic['excluidas_cortas']);
        $this->assertSame(['MANUAL' => 0, 'DISCADOR' => 1], $diagnostic['excluidas_sin_homologacion']);
        $this->assertSame('ABANDONO', $diagnostic['pendientes_homologacion']->sole()->tipificacion_original);
        $this->assertSame(1, $this->xlsxRowCount((new ReporteKpInvestXlsxFastExport)->forRange('2026-10-01', '2026-10-01')->toBinary()));
        $this->assertDatabaseHas('llamadas', ['resultado' => 'ABANDONO', 'tipo_gestion' => 'NO CONTACTO']);
    }

    public function test_date_range_is_inclusive_and_preserves_manual_date_and_dialer_datetime_precision(): void
    {
        $this->insertCatalog('NO CONTESTA', 'NO CONTACTO', 'NO CONTESTAN');
        $this->insertDataOperations('12345678', 1);
        $this->insertGestion('12345678', 'NO CONTESTA', '2026-10-01');
        $this->insertLlamada('12345678', 'NO CONTESTA', '2026-10-02 23:59:59');
        $this->insertLlamada('12345678', 'NO CONTESTA', '2026-10-03 00:00:00');

        $rows = app(ReporteKpInvestQuery::class)->builder('2026-10-01', '2026-10-02')->get();

        $this->assertCount(2, $rows);
        $this->assertSame('2026-10-01', $rows->firstWhere('origen', 'MANUAL')->fecha_gest);
        $this->assertSame('2026-10-02 23:59:59', $rows->firstWhere('origen', 'DISCADOR')->fecha_gest);

        $xlsxRows = $this->xlsxRows((new ReporteKpInvestXlsxFastExport)->forRange('2026-10-01', '2026-10-02')->toBinary());
        $this->assertSame('2026-10-01', $xlsxRows[1][0]);
        $this->assertSame('2026-10-02 23:59:59', $xlsxRows[2][0]);
    }

    public function test_xlsx_and_weekly_mail_use_the_same_query_results_without_sending_real_mail(): void
    {
        $this->insertCatalog('NO CONTESTA', 'NO CONTACTO', 'NO CONTESTAN');
        $this->insertDataOperations('12345678', 1);
        $this->insertGestion('12345678', 'NO CONTESTA', '2026-10-19');
        $this->insertLlamada('12345678', 'NO CONTESTA', '2026-10-24 18:30:00');

        $this->assertSame(2, app(ReporteKpInvestQuery::class)->count('2026-10-19', '2026-10-24'));
        $this->assertSame(3, $this->xlsxRowCount((new ReporteKpInvestXlsxFastExport)->forRange('2026-10-19', '2026-10-24')->toBinary()));

        Carbon::setTestNow(Carbon::parse('2026-10-24 19:30:00', 'America/Lima'));
        config()->set('mailing.kpinvest_to', ['kp@example.test']);
        Mail::fake();
        $this->insertSuccessfulSyncRuns('2026-10-19', '2026-10-24');

        try {
            $this->artisan('gestiones:mail-kpinvest-weekly')->assertExitCode(0);
            Mail::assertSent(ReporteGestionesKpInvestMail::class, function (ReporteGestionesKpInvestMail $mail): bool {
                return $this->xlsxRowCount($mail->data) === 3;
            });
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_read_only_diagnostic_command_outputs_aggregate_quality_metrics(): void
    {
        $this->insertCatalog('NO CONTESTA', 'NO CONTACTO', 'NO CONTESTAN');
        $this->insertDataOperations('12345678', 2);
        $this->insertGestion('12345678', 'NO CONTESTA');
        $this->insertLlamada('12345678', 'ABANDONO', '2026-10-01 10:00:00');

        $diagnostic = app(ReporteKpInvestQuery::class)->diagnostics('2026-10-01', '2026-10-01');
        $this->assertSame(['MANUAL' => 1, 'DISCADOR' => 1], $diagnostic['posibles_multiplicaciones_asignacion']);

        $this->artisan('reporte:diagnostico-kp-invest', [
            '--desde' => '2026-10-01',
            '--hasta' => '2026-10-01',
        ])->expectsOutputToContain('Elegibles por asignación KP Invest')
            ->expectsOutputToContain('Tipificaciones pendientes de homologación')
            ->assertExitCode(0);

        $this->assertDatabaseCount('gestiones', 1);
        $this->assertDatabaseCount('llamadas', 1);
        $this->assertDatabaseCount('data', 2);
    }

    private function insertCatalog(string $source, string $homologated, string $state): void
    {
        DB::table('tipificaciones_kpinvest')->insert([
            'tipificacion' => $source,
            'tipificacion_kpinvest' => $homologated,
            'estado' => $state,
        ]);
    }

    private function insertDataOperations(string $dni, int $count): void
    {
        foreach (range(1, $count) as $index) {
            DB::table('data')->insert([
                'codigo' => "KP-{$dni}-{$index}",
                'dni' => $dni,
                'titular' => "Cliente {$dni}",
                'cartera' => 'KP INVEST',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function insertGestion(string $dni, string $tipificacion, string $fecha = '2026-10-01 09:00:00'): void
    {
        DB::table('gestiones')->insert([
            'fecha_gestion' => $fecha,
            'dni' => $dni,
            'telefono' => '999999999',
            'status' => 'CONTACTO',
            'tipificacion' => $tipificacion,
            'observacion' => 'Gestión manual',
            'fecha_pago' => '2026-10-10',
            'monto_pago' => 100,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertLlamada(string $dni, string $resultado, string $fecha, ?string $tipoGestion = null): void
    {
        DB::table('llamadas')->insert([
            'fecha_gestion' => $fecha,
            'documento' => $dni,
            'telefono' => '988888888',
            'resultado' => $resultado,
            'tipo_gestion' => $tipoGestion,
            'observacion' => 'Llamada de discador',
            'usuario' => 'MARCADOR',
            'cartera' => 'MULTI_OCTUBRE_2026',
            'campana' => 'MULTI KP',
        ]);
    }

    private function insertSuccessfulSyncRuns(string $from, string $to): void
    {
        $day = Carbon::parse($from, 'America/Lima')->startOfDay();
        $end = Carbon::parse($to, 'America/Lima')->startOfDay();

        while ($day->lessThanOrEqualTo($end)) {
            foreach (['gestiones', 'llamadas'] as $process) {
                DB::table('sp_sync_runs')->insert([
                    'id' => (string) Str::uuid(),
                    'process' => $process,
                    'sync_mode' => 'operational',
                    'range_start' => $day->format('Y-m-d H:i:s'),
                    'range_end' => $day->copy()->addDay()->format('Y-m-d H:i:s'),
                    'fetched_count' => 1,
                    'valid_count' => 1,
                    'status' => 'completed',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $day->addDay();
        }
    }

    private function xlsxRowCount(string $binary): int
    {
        return count($this->xlsxRows($binary));
    }

    /** @return array<int, array<int, mixed>> */
    private function xlsxRows(string $binary): array
    {
        $path = tempnam(sys_get_temp_dir(), 'kp_test_').'.xlsx';
        file_put_contents($path, $binary);
        $reader = ReaderFactory::createFromFile($path);
        $rows = [];

        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
                }
            }
        } finally {
            $reader->close();
            @unlink($path);
        }

        return $rows;
    }
}
