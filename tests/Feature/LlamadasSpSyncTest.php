<?php

namespace Tests\Feature;

use App\Services\Cargas\LlamadasSpService;
use App\Services\Cargas\SpSync\SpPeriodLock;
use App\Services\Cargas\SpSync\SpSyncException;
use App\Services\Cargas\SpSync\SpSyncManifest;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LlamadasSpSyncTest extends TestCase
{
    public function test_source_connection_failure_preserves_existing_calls(): void
    {
        DB::table('llamadas')->insert($this->localRow('2026-09-02 08:10:00', 'existing'));
        $service = new LlamadasSpService(fn (): iterable => throw new \RuntimeException('connection denied'));

        try {
            $service->sync(
                '2026-09-02 08:00:00',
                '2026-09-02 09:00:00',
                manifest: $this->manifest(1),
            );
            $this->fail('Expected controlled source failure.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_read_failed', $exception->errorCode);
        }

        $this->assertDatabaseHas('llamadas', ['documento' => 'existing']);
    }

    public function test_maps_columns_and_promotes_valid_staging(): void
    {
        $service = $this->service([$this->row()]);

        $stats = $service->sync(
            '2026-09-02 08:00:00',
            '2026-09-02 09:00:00',
            manifest: $this->manifest(1),
        );

        $this->assertSame(1, $stats['obtenidos']);
        $this->assertSame(1, $stats['insertados']);
        $this->assertSame(0, $stats['errores']);
        $this->assertDatabaseHas('llamadas', [
            'fecha_gestion' => '2026-09-02 08:37:01',
            'documento' => '43115307',
            'resultado' => 'BUZON',
            'tipo_gestion' => 'NO CONTACTO',
            'usuario' => 'MARCADOR',
        ]);
        $this->assertSame("00110831559600535094\n00999999999999999999", DB::table('llamadas')->value('cuenta'));
        $this->assertDatabaseCount('sp_sync_staging', 0);
    }

    public function test_interval_is_semiopen_idempotent_and_preserves_rows_outside_it(): void
    {
        DB::table('llamadas')->insert($this->localRow('2026-09-02 07:59:59', 'outside-before'));
        DB::table('llamadas')->insert($this->localRow('2026-09-02 09:00:00', 'outside-after'));
        DB::table('llamadas')->insert($this->localRow('2026-09-02 08:10:00', 'stale-inside'));

        $service = $this->service([
            $this->row(['fecha_gestion' => '2026-09-02 08:00:00', 'documento' => 'inicio']),
            $this->row(['fecha_gestion' => '2026-09-02 08:59:59', 'documento' => 'fin-menos-uno']),
        ]);

        $service->sync('2026-09-02 08:00:00', '2026-09-02 09:00:00', manifest: $this->manifest(2));
        $service->sync('2026-09-02 08:00:00', '2026-09-02 09:00:00', manifest: $this->manifest(2));

        $this->assertSame(4, DB::table('llamadas')->count());
        $this->assertSame(1, DB::table('llamadas')->where('documento', 'inicio')->count());
        $this->assertSame(1, DB::table('llamadas')->where('documento', 'fin-menos-uno')->count());
        $this->assertSame(1, DB::table('llamadas')->where('documento', 'outside-before')->count());
        $this->assertSame(1, DB::table('llamadas')->where('documento', 'outside-after')->count());
    }

    public function test_empty_source_is_rejected_and_preserves_existing_calls(): void
    {
        DB::table('llamadas')->insert($this->localRow('2026-09-02 08:10:00', 'existing'));
        $service = $this->service([]);

        try {
            $service->sync(
                '2026-09-02 08:00:00',
                '2026-09-02 09:00:00',
                manifest: $this->manifest(0),
            );
            $this->fail('Expected empty source rejection.');
        } catch (SpSyncException $exception) {
            $this->assertSame('empty_source_denied', $exception->errorCode);
        }

        $this->assertDatabaseHas('llamadas', ['documento' => 'existing']);
    }

    public function test_interrupted_read_discards_staging_and_preserves_existing_calls(): void
    {
        DB::table('llamadas')->insert($this->localRow('2026-09-02 08:10:00', 'existing'));
        $service = new LlamadasSpService(function (): Generator {
            yield $this->row(['documento' => 'partial']);
            throw new \RuntimeException('connection lost');
        });

        try {
            $service->sync(
                '2026-09-02 08:00:00',
                '2026-09-02 09:00:00',
                manifest: $this->manifest(1),
            );
            $this->fail('Expected controlled read failure.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_read_failed', $exception->errorCode);
        }

        $this->assertDatabaseCount('llamadas', 1);
        $this->assertDatabaseHas('llamadas', ['documento' => 'existing']);
        $this->assertDatabaseCount('sp_sync_staging', 0);
    }

    public function test_invalid_and_out_of_range_rows_abort_the_whole_replacement(): void
    {
        DB::table('llamadas')->insert($this->localRow('2026-09-02 08:10:00', 'existing'));
        $service = $this->service([
            $this->row(['documento' => 'valid']),
            $this->row(['fecha_gestion' => '2026-09-02 09:00:00', 'documento' => 'outside']),
            $this->row(['fecha_gestion' => 'invalid', 'documento' => 'invalid']),
        ]);

        try {
            $service->sync(
                '2026-09-02 08:00:00',
                '2026-09-02 09:00:00',
                manifest: $this->manifest(3),
            );
            $this->fail('Expected row rejection.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_rows_rejected', $exception->errorCode);
        }

        $this->assertDatabaseHas('llamadas', ['documento' => 'existing']);
        $this->assertDatabaseHas('sp_sync_runs', ['process' => 'llamadas', 'rejected_count' => 2]);
    }

    public function test_authoritative_count_rejects_an_incomplete_response(): void
    {
        DB::table('llamadas')->insert($this->localRow('2026-09-02 08:10:00', 'existing'));
        $service = $this->service([$this->row(['documento' => 'only-one'])]);

        try {
            $service->sync(
                '2026-09-02 08:00:00',
                '2026-09-02 09:00:00',
                manifest: $this->manifest(2),
            );
            $this->fail('Expected manifest mismatch.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_count_mismatch', $exception->errorCode);
        }

        $this->assertDatabaseHas('llamadas', ['documento' => 'existing']);
        $this->assertDatabaseMissing('llamadas', ['documento' => 'only-one']);
    }

    public function test_promotion_error_rolls_back_deleted_calls(): void
    {
        DB::table('llamadas')->insert($this->localRow('2026-09-02 08:10:00', 'existing'));
        $service = new class(fn (): iterable => [$this->row()]) extends LlamadasSpService
        {
            protected function insertBatch(array $batch): void
            {
                throw new \RuntimeException('insert failed');
            }
        };

        try {
            $service->sync(
                '2026-09-02 08:00:00',
                '2026-09-02 09:00:00',
                manifest: $this->manifest(1),
            );
            $this->fail('Expected promotion failure.');
        } catch (SpSyncException $exception) {
            $this->assertSame('promotion_failed', $exception->errorCode);
        }

        $this->assertDatabaseHas('llamadas', ['documento' => 'existing']);
    }

    public function test_overlapping_day_lock_rejects_sync_before_source_read(): void
    {
        $sourceRead = false;
        $lock = Cache::lock(SpPeriodLock::name('llamadas', '2026-09-02'), 60);
        $this->assertTrue($lock->get());

        try {
            $service = new LlamadasSpService(function () use (&$sourceRead): iterable {
                $sourceRead = true;

                return [$this->row()];
            });

            try {
                $service->sync(
                    '2026-09-02 08:00:00',
                    '2026-09-02 09:00:00',
                    manifest: $this->manifest(1),
                );
                $this->fail('Expected overlapping lock rejection.');
            } catch (SpSyncException $exception) {
                $this->assertSame('period_overlap', $exception->errorCode);
            }
        } finally {
            $lock->release();
        }

        $this->assertFalse($sourceRead);
    }

    public function test_inserts_in_chunks_of_two_thousand(): void
    {
        $source = function (): iterable {
            for ($i = 0; $i < 2001; $i++) {
                yield $this->row([
                    'fecha_gestion' => '2026-09-02 08:'.str_pad((string) intdiv($i, 60), 2, '0', STR_PAD_LEFT).':'.str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT),
                    'documento' => (string) $i,
                ]);
            }
        };
        $service = new LlamadasSpService(fn () => $source());

        $stats = $service->sync(
            '2026-09-02 08:00:00',
            '2026-09-02 09:00:00',
            manifest: $this->manifest(2001),
        );

        $this->assertSame(2001, $stats['insertados']);
        $this->assertDatabaseCount('llamadas', 2001);
    }

    public function test_dry_run_can_measure_without_manifest_and_never_modifies_local_data(): void
    {
        DB::table('llamadas')->insert($this->localRow('2026-09-02 08:15:00', 'existing'));
        $service = $this->service([$this->row()]);

        $stats = $service->sync('2026-09-02 08:00:00', '2026-09-02 09:00:00', true);

        $this->assertSame(1, $stats['obtenidos']);
        $this->assertSame(0, $stats['insertados']);
        $this->assertSame('validated_unverified', $stats['estado']);
        $this->assertDatabaseCount('llamadas', 1);
        $this->assertDatabaseHas('llamadas', ['documento' => 'existing']);
    }

    public function test_command_splits_a_dry_run_backfill_by_day_without_writing(): void
    {
        $ranges = [];
        app()->instance(LlamadasSpService::class, new LlamadasSpService(
            function (string $from, string $to) use (&$ranges): iterable {
                $ranges[] = [$from, $to];

                yield $this->row(['fecha_gestion' => $from]);
            },
        ));

        $this->artisan('llamadas:sync-sp-hourly', [
            '--from' => '2026-09-01 00:00:00',
            '--to' => '2026-09-03 00:00:00',
            '--dry-run' => true,
        ])->assertExitCode(0);

        $this->assertSame([
            ['2026-09-01 00:00:00', '2026-09-02 00:00:00'],
            ['2026-09-02 00:00:00', '2026-09-03 00:00:00'],
        ], $ranges);
        $this->assertDatabaseCount('llamadas', 0);
    }

    /** @param array<int, array<string, mixed>> $rows */
    private function service(array $rows): LlamadasSpService
    {
        return new LlamadasSpService(fn () => $rows);
    }

    private function manifest(int $count): SpSyncManifest
    {
        return new SpSyncManifest($count, 'fixture-llamadas-2026-09-02');
    }

    /** @param array<string, mixed> $replace */
    private function row(array $replace = []): array
    {
        return array_merge([
            'Fecha Gestión' => '2026-09-02 08:37:01',
            'fecha_inicio' => '2026-09-02 08:37:01',
            'fecha_final' => '2026-09-02 08:37:01',
            'documento' => '43115307',
            'cuenta' => "00110831559600535094\n00999999999999999999",
            'telefono' => '966704305',
            'variable' => '',
            'cliente' => 'ABRAHAM FLORES ESPINOZA',
            'cartera' => 'MULTI_AGOSTO_2026',
            'campana' => 'MULTI_CD+AGOSTO_01092026',
            'codigo_estado' => '5',
            'resultado' => 'BUZON',
            'tipo_gestion' => 'NO CONTACTO',
            'observacion' => 'BUZON',
            'usuario' => 'MARCADOR',
        ], $replace);
    }

    /** @return array<string, mixed> */
    private function localRow(string $fecha, string $documento): array
    {
        return [
            'fecha_gestion' => $fecha,
            'documento' => $documento,
        ];
    }
}
