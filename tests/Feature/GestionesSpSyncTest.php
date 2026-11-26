<?php

namespace Tests\Feature;

use App\Services\Cargas\GestionesSpService;
use App\Services\Cargas\SpSync\SpPeriodLock;
use App\Services\Cargas\SpSync\SpSyncException;
use App\Services\Cargas\SpSync\SpSyncManifest;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class GestionesSpSyncTest extends TestCase
{
    public function test_connection_failure_before_import_preserves_local_period_and_is_audited(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'original');
        $service = new GestionesSpService(fn (): iterable => throw new \RuntimeException('access denied'));

        try {
            $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(1));
            $this->fail('Expected controlled source error.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_read_failed', $exception->errorCode);
            $this->assertNotNull($exception->runId);
        }

        $this->assertDatabaseHas('gestiones', ['dni' => 'original']);
        $this->assertDatabaseHas('sp_sync_runs', [
            'process' => 'gestiones',
            'status' => 'failed',
            'error_code' => 'source_read_failed',
        ]);
    }

    public function test_read_failure_during_extraction_never_opens_replacement_transaction(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'original');
        $service = new GestionesSpService(function (): Generator {
            yield $this->sourceRow(['DNI' => 'new-one']);
            throw new \RuntimeException('stream interrupted');
        });

        try {
            $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(1));
            $this->fail('Expected controlled source error.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_read_failed', $exception->errorCode);
        }

        $this->assertDatabaseCount('gestiones', 1);
        $this->assertDatabaseHas('gestiones', ['dni' => 'original']);
        $this->assertDatabaseCount('sp_sync_staging', 0);
    }

    public function test_insert_failure_rolls_back_original_period(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'original');
        $service = new class(fn (): iterable => [$this->sourceRow(['DNI' => 'new-one'])]) extends GestionesSpService
        {
            protected function insertBatch(array $batch): void
            {
                throw new \RuntimeException('local insert failed');
            }
        };

        try {
            $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(1));
            $this->fail('Expected controlled promotion error.');
        } catch (SpSyncException $exception) {
            $this->assertSame('promotion_failed', $exception->errorCode);
        }

        $this->assertDatabaseCount('gestiones', 1);
        $this->assertDatabaseHas('gestiones', ['dni' => 'original']);
    }

    public function test_empty_source_requires_zero_manifest_and_explicit_authorization(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'original');
        $service = new GestionesSpService(fn (): iterable => []);

        try {
            $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(0));
            $this->fail('Expected empty source rejection.');
        } catch (SpSyncException $exception) {
            $this->assertSame('empty_source_denied', $exception->errorCode);
        }

        $stats = $service->sync(
            '2026-10-01',
            '2026-10-01',
            allowEmpty: true,
            manifest: $this->manifest(0),
        );

        $this->assertSame('completed', $stats['estado']);
        $this->assertSame(1, $stats['reemplazados']);
        $this->assertDatabaseCount('gestiones', 0);
    }

    public function test_invalid_or_out_of_range_rows_reject_entire_extraction(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'day-one-original');
        $this->insertLocal('2026-10-02 09:00:00', 'day-two-original');
        $service = new GestionesSpService(fn (): iterable => [
            $this->sourceRow(['DNI' => 'valid']),
            $this->sourceRow(['FECHA GESTION' => '2026-10-02', 'DNI' => 'wrong-period']),
            $this->sourceRow(['FECHA GESTION' => 'invalid-date', 'DNI' => 'invalid']),
        ]);

        try {
            $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(3));
            $this->fail('Expected row validation failure.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_rows_rejected', $exception->errorCode);
        }

        $this->assertDatabaseCount('gestiones', 2);
        $this->assertDatabaseHas('gestiones', ['dni' => 'day-one-original']);
        $this->assertDatabaseHas('gestiones', ['dni' => 'day-two-original']);
        $this->assertDatabaseHas('sp_sync_runs', ['rejected_count' => 2, 'status' => 'failed']);
    }

    public function test_authoritative_count_detects_incomplete_response(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'original');
        $service = new GestionesSpService(fn (): iterable => [$this->sourceRow(['DNI' => 'only-one'])]);

        try {
            $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(2));
            $this->fail('Expected manifest mismatch.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_count_mismatch', $exception->errorCode);
        }

        $this->assertDatabaseHas('gestiones', ['dni' => 'original']);
        $this->assertDatabaseMissing('gestiones', ['dni' => 'only-one']);
    }

    public function test_authoritative_checksum_mismatch_preserves_the_original_period(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'original');
        $service = new GestionesSpService(fn (): iterable => [$this->sourceRow(['DNI' => 'new-one'])]);
        $manifest = new SpSyncManifest(1, 'fixture-with-checksum', str_repeat('0', 64));

        try {
            $service->sync('2026-10-01', '2026-10-01', manifest: $manifest);
            $this->fail('Expected checksum mismatch.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_checksum_mismatch', $exception->errorCode);
        }

        $this->assertDatabaseHas('gestiones', ['dni' => 'original']);
        $this->assertDatabaseMissing('gestiones', ['dni' => 'new-one']);
    }

    public function test_missing_authoritative_manifest_fails_closed_after_staging(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'original');
        $service = new GestionesSpService(fn (): iterable => [$this->sourceRow(['DNI' => 'new-one'])]);

        try {
            $service->sync('2026-10-01', '2026-10-01');
            $this->fail('Expected missing manifest failure.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_manifest_missing', $exception->errorCode);
        }

        $this->assertDatabaseHas('gestiones', ['dni' => 'original']);
        $this->assertDatabaseCount('sp_sync_staging', 0);
    }

    public function test_successful_sync_promotes_staging_and_replaces_only_requested_period(): void
    {
        $this->insertLocal('2026-09-30 09:00:00', 'outside');
        $this->insertLocal('2026-10-01 09:00:00', 'stale');
        $ranges = [];
        $service = new GestionesSpService(function (string $from, string $to) use (&$ranges): iterable {
            $ranges[] = [$from, $to];

            return [
                $this->sourceRow(['DNI' => 'new-one']),
                $this->sourceRow(['DNI' => 'new-two']),
            ];
        });

        $stats = $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(2));

        $this->assertSame([['2026-10-01', '2026-10-02']], $ranges);
        $this->assertSame(2, $stats['recuperados']);
        $this->assertSame(2, $stats['insertados']);
        $this->assertSame(1, $stats['reemplazados']);
        $this->assertTrue($stats['manifiesto_verificado']);
        $this->assertDatabaseCount('gestiones', 3);
        $this->assertDatabaseHas('gestiones', ['dni' => 'outside']);
        $this->assertDatabaseMissing('gestiones', ['dni' => 'stale']);
        $this->assertDatabaseCount('sp_sync_staging', 0);
    }

    public function test_matching_authoritative_checksum_is_verified(): void
    {
        $service = new GestionesSpService(fn (): iterable => [$this->sourceRow(['DNI' => 'checksum-row'])]);
        $measured = $service->sync('2026-10-01', '2026-10-01', dryRun: true);
        $manifest = new SpSyncManifest(1, 'fixture-signed-manifest', $measured['checksum']);

        $stats = $service->sync('2026-10-01', '2026-10-01', manifest: $manifest);

        $this->assertTrue($stats['manifiesto_verificado']);
        $this->assertSame($measured['checksum'], $stats['checksum']);
        $this->assertDatabaseHas('gestiones', ['dni' => 'checksum-row']);
    }

    public function test_rerunning_a_period_is_idempotent_and_preserves_other_dates(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'day-one-old');
        $this->insertLocal('2026-10-02 09:00:00', 'day-two-old');
        $service = new GestionesSpService(fn (): iterable => [$this->sourceRow(['DNI' => 'historical'])]);

        $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(1));
        $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(1));

        $this->assertSame(2, DB::table('gestiones')->count());
        $this->assertSame(1, DB::table('gestiones')->where('dni', 'historical')->count());
        $this->assertDatabaseHas('gestiones', ['dni' => 'day-two-old']);
    }

    public function test_day_lock_rejects_partially_overlapping_period_before_source_read(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'original');
        $sourceRead = false;
        $lock = Cache::lock(SpPeriodLock::name('gestiones', '2026-10-02'), 60);
        $this->assertTrue($lock->get());

        try {
            $service = new GestionesSpService(function () use (&$sourceRead): iterable {
                $sourceRead = true;

                return [$this->sourceRow()];
            });

            try {
                $service->sync('2026-10-01', '2026-10-02', manifest: $this->manifest(1));
                $this->fail('Expected overlapping lock rejection.');
            } catch (SpSyncException $exception) {
                $this->assertSame('period_overlap', $exception->errorCode);
            }
        } finally {
            $lock->release();
        }

        $this->assertFalse($sourceRead);
        $this->assertDatabaseHas('gestiones', ['dni' => 'original']);
    }

    public function test_loads_more_than_one_batch_without_losing_rows(): void
    {
        $service = new GestionesSpService(function (): Generator {
            for ($index = 0; $index < 2001; $index++) {
                yield $this->sourceRow(['DNI' => (string) (10000000 + $index)]);
            }
        });

        $stats = $service->sync('2026-10-01', '2026-10-01', manifest: $this->manifest(2001));

        $this->assertSame(2001, $stats['insertados']);
        $this->assertDatabaseCount('gestiones', 2001);
    }

    public function test_command_requires_and_accepts_an_audited_manifest(): void
    {
        $this->insertLocal('2026-10-01 09:00:00', 'original');
        app()->instance(
            GestionesSpService::class,
            new GestionesSpService(fn (): iterable => [$this->sourceRow(['DNI' => 'command-row'])]),
        );

        $this->artisan('gestiones:sync-sp-hourly', [
            '--from' => '2026-10-01',
            '--to' => '2026-10-01',
        ])->assertExitCode(1);
        $this->assertDatabaseHas('gestiones', ['dni' => 'original']);

        $this->artisan('gestiones:sync-sp-hourly', [
            '--from' => '2026-10-01',
            '--to' => '2026-10-01',
            '--expected-count' => '1',
            '--manifest-reference' => 'fixture-command-20261001',
        ])->assertExitCode(0);

        $this->assertDatabaseHas('gestiones', ['dni' => 'command-row']);
        $this->assertDatabaseMissing('gestiones', ['dni' => 'original']);
    }

    private function manifest(int $count): SpSyncManifest
    {
        return new SpSyncManifest($count, 'fixture-gestiones-2026-10-01');
    }

    /** @param array<string, mixed> $replace */
    private function sourceRow(array $replace = []): array
    {
        return array_merge([
            'FECHA GESTION' => '2026-10-01',
            'DNI' => '12345678',
            'TELEFONO' => '999999999',
            'STATUS' => 'CONTACTO',
            'TIPIFICACION' => 'PPC',
            'NOMBRE' => 'Agente',
        ], $replace);
    }

    private function insertLocal(string $date, string $dni): void
    {
        DB::table('gestiones')->insert([
            'fecha_gestion' => $date,
            'dni' => $dni,
            'status' => 'ORIGINAL',
            'tipificacion' => 'ORIGINAL',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
