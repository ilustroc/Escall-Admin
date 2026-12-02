<?php

namespace Tests\Feature;

use App\Services\Cargas\GestionesSpService;
use App\Services\Cargas\SpSync\SpSyncException;
use App\Services\Cargas\SpSync\SpSyncPolicy;
use App\Services\Cargas\SpSync\SpSyncSnapshotService;
use Generator;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SpSyncOperationalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sp_sync.operational_enabled', true);
        config()->set('sp_sync.read_attempts', 1);
        config()->set('sp_sync.retry_delay_ms', 0);
    }

    public function test_operational_mode_without_manifest_promotes_and_stays_unverified(): void
    {
        $service = $this->service([$this->row('new')]);

        $stats = $service->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());

        $this->assertSame('completed', $stats['estado']);
        $this->assertSame('operational', $stats['modo']);
        $this->assertFalse($stats['manifiesto_verificado']);
        $this->assertSame(1, $stats['insertados']);
        $this->assertNotNull($stats['snapshot_id']);
        $this->assertDatabaseHas('sp_sync_runs', [
            'id' => $stats['run_id'],
            'sync_mode' => 'operational',
            'manifest_verified' => false,
        ]);
    }

    public function test_operational_mode_must_be_explicitly_enabled(): void
    {
        config()->set('sp_sync.operational_enabled', false);

        try {
            $this->service([$this->row('new')])->sync(
                '2026-11-26',
                '2026-11-26',
                policy: SpSyncPolicy::operational(),
            );
            $this->fail('Expected operational mode rejection.');
        } catch (SpSyncException $exception) {
            $this->assertSame('operational_mode_disabled', $exception->errorCode);
        }

        $this->assertDatabaseCount('gestiones', 0);
    }

    public function test_empty_operational_extraction_with_local_rows_is_blocked(): void
    {
        $this->insertMapped($this->row('existing'));

        $this->expectOperationalError([], 'operational_empty_source_with_local_data');

        $this->assertDatabaseHas('gestiones', ['dni' => 'existing']);
    }

    public function test_empty_operational_extraction_without_local_rows_is_audited_without_changes(): void
    {
        $stats = $this->service([])->sync(
            '2026-11-26',
            '2026-11-26',
            policy: SpSyncPolicy::operational(),
        );

        $this->assertSame('completed_no_changes', $stats['estado']);
        $this->assertSame(0, $stats['insertados']);
        $this->assertNull($stats['snapshot_id']);
        $this->assertFalse($stats['manifiesto_verificado']);
    }

    public function test_fewer_source_rows_than_local_rows_are_blocked(): void
    {
        $this->insertMapped($this->row('a'));
        $this->insertMapped($this->row('b'));

        $this->expectOperationalError([$this->row('a')], 'operational_source_loss_detected');

        $this->assertDatabaseCount('gestiones', 2);
    }

    public function test_more_source_rows_still_block_when_an_existing_row_disappears(): void
    {
        $this->insertMapped($this->row('a'));
        $this->insertMapped($this->row('b'));

        $this->expectOperationalError(
            [$this->row('a'), $this->row('c'), $this->row('d')],
            'operational_source_loss_detected',
        );

        $run = DB::table('sp_sync_runs')->latest('created_at')->first();
        $this->assertSame(1, (int) $run->missing_count);
        $this->assertSame(2, (int) $run->added_count);
        $this->assertDatabaseHas('gestiones', ['dni' => 'b']);
    }

    public function test_multiplicity_comparison_detects_one_missing_identical_row(): void
    {
        $this->insertMapped($this->row('duplicate'));
        $this->insertMapped($this->row('duplicate'));

        $this->expectOperationalError(
            [$this->row('duplicate'), $this->row('new-1'), $this->row('new-2')],
            'operational_source_loss_detected',
        );

        $run = DB::table('sp_sync_runs')->latest('created_at')->first();
        $this->assertSame(1, (int) $run->missing_count);
    }

    public function test_invalid_rows_abort_operational_sync_without_replacing_local_rows(): void
    {
        $this->insertMapped($this->row('existing'));

        try {
            $this->service([$this->row('existing'), $this->row('bad', '2026-11-27')])->sync(
                '2026-11-26',
                '2026-11-26',
                policy: SpSyncPolicy::operational(),
            );
            $this->fail('Expected invalid row rejection.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_rows_rejected', $exception->errorCode);
        }

        $this->assertDatabaseHas('gestiones', ['dni' => 'existing']);
    }

    public function test_interrupted_operational_read_is_retried_from_zero_and_never_promotes_partial_staging(): void
    {
        config()->set('sp_sync.read_attempts', 3);
        $attempts = 0;
        $service = new GestionesSpService(function () use (&$attempts): iterable {
            $attempts++;
            if ($attempts < 3) {
                return (function (): Generator {
                    yield $this->row('partial');
                    throw new \RuntimeException('stream interrupted');
                })();
            }

            return [$this->row('complete')];
        });

        $stats = $service->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());

        $this->assertSame(3, $attempts);
        $this->assertDatabaseMissing('gestiones', ['dni' => 'partial']);
        $this->assertDatabaseHas('gestiones', ['dni' => 'complete']);
        $this->assertDatabaseHas('sp_sync_runs', ['id' => $stats['run_id'], 'source_attempts' => 3]);
    }

    public function test_source_read_failure_stops_after_the_configured_attempt_limit(): void
    {
        config()->set('sp_sync.read_attempts', 3);
        $attempts = 0;
        $service = new GestionesSpService(function () use (&$attempts): iterable {
            $attempts++;
            throw new \RuntimeException('Gesthor unavailable');
        });

        try {
            $service->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
            $this->fail('Expected source read failure.');
        } catch (SpSyncException $exception) {
            $this->assertSame('source_read_failed', $exception->errorCode);
        }

        $this->assertSame(3, $attempts);
        $this->assertSame(3, (int) DB::table('sp_sync_runs')->value('source_attempts'));
        $this->assertDatabaseCount('gestiones', 0);
    }

    public function test_operational_insert_failure_rolls_back_target_and_snapshot(): void
    {
        $this->insertMapped($this->row('existing'));
        $service = new class(fn (): iterable => [$this->row('existing'), $this->row('new')]) extends GestionesSpService
        {
            protected function insertBatch(array $batch): void
            {
                throw new \RuntimeException('insert failed');
            }
        };

        try {
            $service->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
            $this->fail('Expected promotion failure.');
        } catch (SpSyncException $exception) {
            $this->assertSame('promotion_failed', $exception->errorCode);
        }

        $this->assertDatabaseCount('gestiones', 1);
        $this->assertDatabaseHas('gestiones', ['dni' => 'existing']);
        $this->assertDatabaseCount('sp_sync_snapshots', 0);
    }

    public function test_snapshot_is_created_and_can_restore_the_previous_period(): void
    {
        $this->insertMapped($this->row('existing'));
        $stats = $this->service([$this->row('existing'), $this->row('new')])->sync(
            '2026-11-26',
            '2026-11-26',
            policy: SpSyncPolicy::operational(),
        );

        $this->assertDatabaseCount('gestiones', 2);
        $this->assertDatabaseHas('sp_sync_snapshots', [
            'id' => $stats['snapshot_id'],
            'record_count' => 1,
            'status' => 'available',
        ]);

        $restored = app(SpSyncSnapshotService::class)->restore($stats['snapshot_id'], 'INC-2026-1202-ROLLBACK');

        $this->assertSame(1, $restored['restored']);
        $this->assertDatabaseCount('gestiones', 1);
        $this->assertDatabaseHas('gestiones', ['dni' => 'existing']);
        $this->assertDatabaseMissing('gestiones', ['dni' => 'new']);
        $this->assertDatabaseHas('sp_sync_snapshots', ['id' => $stats['snapshot_id'], 'status' => 'restored']);
    }

    public function test_snapshot_retention_prunes_personal_payload_but_preserves_audit_metadata(): void
    {
        $this->insertMapped($this->row('existing'));
        $stats = $this->service([$this->row('existing'), $this->row('new')])->sync(
            '2026-11-26',
            '2026-11-26',
            policy: SpSyncPolicy::operational(),
        );
        DB::table('sp_sync_snapshots')->where('id', $stats['snapshot_id'])->update(['expires_at' => now()->subDay()]);

        $pruned = app(SpSyncSnapshotService::class)->pruneExpired();

        $this->assertSame(1, $pruned);
        $this->assertDatabaseHas('sp_sync_snapshots', ['id' => $stats['snapshot_id'], 'status' => 'pruned']);
        $this->assertDatabaseMissing('sp_sync_snapshot_rows', ['snapshot_id' => $stats['snapshot_id']]);
    }

    public function test_rerunning_same_operational_period_does_not_duplicate_or_create_another_snapshot(): void
    {
        $service = $this->service([$this->row('same')]);
        $first = $service->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
        $second = $service->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());

        $this->assertSame('completed', $first['estado']);
        $this->assertSame('completed_no_changes', $second['estado']);
        $this->assertDatabaseCount('gestiones', 1);
        $this->assertDatabaseCount('sp_sync_snapshots', 1);
    }

    public function test_audited_authorization_allows_a_nonempty_legitimate_source_change(): void
    {
        $this->insertMapped($this->row('old'));
        $stats = $this->service([$this->row('corrected')])->sync(
            '2026-11-26',
            '2026-11-26',
            policy: SpSyncPolicy::operational(true, 'INC-2026-1202-GESTHOR-CORRECTION'),
        );

        $this->assertSame('completed', $stats['estado']);
        $this->assertDatabaseMissing('gestiones', ['dni' => 'old']);
        $this->assertDatabaseHas('gestiones', ['dni' => 'corrected']);
        $this->assertDatabaseHas('sp_sync_runs', [
            'id' => $stats['run_id'],
            'source_loss_authorized' => true,
            'change_reference' => 'INC-2026-1202-GESTHOR-CORRECTION',
        ]);
    }

    private function expectOperationalError(array $rows, string $errorCode): void
    {
        try {
            $this->service($rows)->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
            $this->fail("Expected {$errorCode}.");
        } catch (SpSyncException $exception) {
            $this->assertSame($errorCode, $exception->errorCode);
        }
    }

    /** @param array<int,array<string,mixed>> $rows */
    private function service(array $rows): GestionesSpService
    {
        return new GestionesSpService(fn (): iterable => $rows);
    }

    /** @return array<string,mixed> */
    private function row(string $dni, string $date = '2026-11-26'): array
    {
        return [
            'FECHA GESTION' => $date,
            'DNI' => $dni,
            'TELEFONO' => '999999999',
            'STATUS' => 'CONTACTO',
            'TIPIFICACION' => 'PPC',
            'NOMBRE' => 'Agente',
        ];
    }

    /** @param array<string,mixed> $source */
    private function insertMapped(array $source): void
    {
        $mapped = (new GestionesSpService(fn (): iterable => []))->mapRow($source);
        DB::table('gestiones')->insert(array_merge($mapped, [
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
