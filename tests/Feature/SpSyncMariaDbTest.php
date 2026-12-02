<?php

namespace Tests\Feature;

use App\Services\Cargas\GestionesSpService;
use App\Services\Cargas\LlamadasSpService;
use App\Services\Cargas\SpSync\SpPeriodLock;
use App\Services\Cargas\SpSync\SpSyncException;
use App\Services\Cargas\SpSync\SpSyncPolicy;
use App\Services\Cargas\SpSync\SpSyncSnapshotService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PDO;
use Tests\MariaDbTestCase;

class SpSyncMariaDbTest extends MariaDbTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sp_sync.operational_enabled', true);
        config()->set('sp_sync.read_attempts', 1);
        config()->set('sp_sync.retry_delay_ms', 0);
    }

    public function test_additive_migration_preserves_existing_rows_and_creates_innodb_foreign_keys(): void
    {
        $migration = require database_path('migrations/2026_12_02_000001_add_operational_sp_sync_safety.php');
        $migration->down();
        DB::table('gestiones')->insert($this->gestionTarget('existing'));
        DB::table('llamadas')->insert(['fecha_gestion' => '2026-11-26 09:00:00', 'documento' => 'existing-call']);

        $migration->up();

        $this->assertDatabaseHas('gestiones', ['dni' => 'existing']);
        $this->assertDatabaseHas('llamadas', ['documento' => 'existing-call']);
        $tables = ['sp_sync_runs', 'sp_sync_staging', 'sp_sync_local_staging', 'sp_sync_snapshots', 'sp_sync_snapshot_rows', 'sp_sync_report_deliveries'];
        $engines = DB::table('information_schema.tables')
            ->where('table_schema', 'escall_sp_test')
            ->whereIn('table_name', $tables)
            ->pluck('engine', 'table_name');
        $this->assertCount(count($tables), $engines);
        foreach ($tables as $table) {
            $this->assertSame('InnoDB', $engines[$table]);
        }
        $foreignKeys = DB::table('information_schema.referential_constraints')
            ->where('constraint_schema', 'escall_sp_test')
            ->whereIn('table_name', ['sp_sync_staging', 'sp_sync_local_staging', 'sp_sync_snapshots', 'sp_sync_snapshot_rows'])
            ->count();
        $this->assertSame(4, $foreignKeys);
    }

    public function test_migration_converts_myisam_sync_tables_to_innodb_preserving_audit_rows_and_enables_rollback(): void
    {
        $migration = require database_path('migrations/2026_12_02_000001_add_operational_sp_sync_safety.php');
        $migration->down();
        $this->downgradeSyncTablesToMyIsam();

        $legacyRunId = (string) Str::uuid();
        DB::table('sp_sync_runs')->insert([
            'id' => $legacyRunId,
            'process' => 'gestiones',
            'range_start' => '2026-10-26 00:00:00',
            'range_end' => '2026-10-27 00:00:00',
            'fetched_count' => 15,
            'valid_count' => 15,
            'rejected_count' => 0,
            'replaced_count' => 10,
            'promoted_count' => 15,
            'status' => 'completed',
            'manifest_verified' => 1,
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ]);
        DB::table('gestiones')->insert($this->gestionTarget('existing'));
        DB::table('llamadas')->insert(['fecha_gestion' => '2026-11-26 09:00:00', 'documento' => 'existing-call']);

        $migration->up();

        $tables = [
            'gestiones',
            'llamadas',
            'sp_sync_runs',
            'sp_sync_staging',
            'sp_sync_local_staging',
            'sp_sync_snapshots',
            'sp_sync_snapshot_rows',
            'sp_sync_report_deliveries',
        ];
        $engines = DB::table('information_schema.tables')
            ->where('table_schema', 'escall_sp_test')
            ->whereIn('table_name', $tables)
            ->get(['TABLE_NAME as table_name', 'ENGINE as engine'])
            ->pluck('engine', 'table_name');

        foreach ($tables as $table) {
            $this->assertSame('InnoDB', $engines[$table] ?? null, "Table {$table} must be InnoDB.");
        }

        $this->assertDatabaseHas('sp_sync_runs', ['id' => $legacyRunId, 'status' => 'completed', 'promoted_count' => 15]);
        $this->assertDatabaseHas('gestiones', ['dni' => 'existing']);
        $this->assertDatabaseHas('llamadas', ['documento' => 'existing-call']);

        $stagingFkExists = DB::table('information_schema.referential_constraints')
            ->where('constraint_schema', 'escall_sp_test')
            ->where('table_name', 'sp_sync_staging')
            ->where('referenced_table_name', 'sp_sync_runs')
            ->exists();
        $this->assertTrue($stagingFkExists);

        $failingService = new class(fn (): iterable => [$this->gestionSource('existing'), $this->gestionSource('new')]) extends GestionesSpService
        {
            protected function insertBatch(array $batch): void
            {
                DB::table('gestiones')->insert(array_slice($batch, 0, 1));
                throw new \RuntimeException('synthetic failure after conversion');
            }
        };

        try {
            $failingService->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
            $this->fail('Expected promotion rollback.');
        } catch (SpSyncException $exception) {
            $this->assertSame('promotion_failed', $exception->errorCode);
        }

        $this->assertDatabaseCount('gestiones', 1);
        $this->assertDatabaseHas('gestiones', ['dni' => 'existing']);
        $this->assertDatabaseCount('sp_sync_snapshots', 0);
        $this->assertDatabaseHas('sp_sync_runs', ['id' => $legacyRunId, 'status' => 'completed']);
    }

    public function test_migration_aborts_before_ddl_when_myisam_staging_has_orphan_rows(): void
    {
        $migration = require database_path('migrations/2026_12_02_000001_add_operational_sp_sync_safety.php');
        $migration->down();
        $this->downgradeSyncTablesToMyIsam();

        DB::table('sp_sync_staging')->insert([
            'run_id' => (string) Str::uuid(),
            'sequence' => 1,
            'payload' => json_encode(['dni' => 'orphan'], JSON_THROW_ON_ERROR),
            'row_checksum' => str_repeat('b', 64),
        ]);

        try {
            $migration->up();
            $this->fail('Expected orphan preflight failure.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('huérfanas', $exception->getMessage());
        }

        $engines = DB::table('information_schema.tables')
            ->where('table_schema', 'escall_sp_test')
            ->whereIn('table_name', ['sp_sync_runs', 'sp_sync_staging'])
            ->get(['TABLE_NAME as table_name', 'ENGINE as engine'])
            ->pluck('engine', 'table_name');

        $this->assertSame('MyISAM', $engines['sp_sync_runs'] ?? null);
        $this->assertSame('MyISAM', $engines['sp_sync_staging'] ?? null);
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('sp_sync_local_staging'));
    }

    public function test_source_and_target_hashes_are_equivalent_for_edge_values_and_multiplicity(): void
    {
        $source = [
            $this->gestionSource('00123456', [
                'TELEFONO' => '0011223344',
                'OBSERVACION' => str_repeat('Ñandú & cobranza / ', 25),
                'FECHA_PAGO' => '2026-11-30',
                'MONTO_PAGO' => '001250',
            ]),
            $this->gestionSource('00123456', [
                'TELEFONO' => '',
                'OBSERVACION' => null,
                'FECHA_PAGO' => null,
                'MONTO_PAGO' => null,
            ]),
            $this->gestionSource('00123456', [
                'TELEFONO' => '',
                'OBSERVACION' => null,
                'FECHA_PAGO' => null,
                'MONTO_PAGO' => null,
            ]),
        ];
        $service = new GestionesSpService(fn (): iterable => $source);

        $first = $service->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
        $second = $service->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());

        $this->assertSame('completed', $first['estado']);
        $this->assertSame('completed_no_changes', $second['estado']);
        $this->assertSame(0, $second['faltantes']);
        $this->assertSame(0, $second['nuevos']);
        $this->assertSame(2, DB::table('gestiones')->whereNull('telefono')->count());
        $this->assertSame(3, DB::table('gestiones')->where('dni', '00123456')->count());
        $this->assertSame(1250, (int) DB::table('gestiones')->whereNotNull('monto_pago')->value('monto_pago'));
    }

    public function test_legitimate_origin_edit_is_blocked_then_requires_audited_authorization(): void
    {
        $initial = new GestionesSpService(fn (): iterable => [$this->gestionSource('client', ['OBSERVACION' => '09:00 original'])]);
        $initial->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
        $changed = new GestionesSpService(fn (): iterable => [$this->gestionSource('client', [
            'OBSERVACION' => '10:00 corregida',
            'TIPIFICACION' => 'PROMESA DE PAGO',
            'FECHA_PAGO' => '2026-11-30',
            'MONTO_PAGO' => '250',
        ])]);

        try {
            $changed->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
            $this->fail('Expected source loss/change detection.');
        } catch (SpSyncException $exception) {
            $this->assertSame('operational_source_loss_detected', $exception->errorCode);
        }
        $this->assertDatabaseHas('gestiones', ['observacion' => '09:00 original']);

        $stats = $changed->sync(
            '2026-11-26',
            '2026-11-26',
            policy: SpSyncPolicy::operational(true, 'INC-GESTHOR-EDIT-20261202'),
        );

        $this->assertDatabaseHas('gestiones', ['observacion' => '10:00 corregida', 'tipificacion' => 'PROMESA DE PAGO']);
        $this->assertDatabaseHas('sp_sync_runs', [
            'id' => $stats['run_id'],
            'source_loss_authorized' => 1,
            'change_reference' => 'INC-GESTHOR-EDIT-20261202',
        ]);
    }

    public function test_innodb_rolls_back_delete_snapshot_and_partial_promotion_on_insert_failure(): void
    {
        DB::table('gestiones')->insert($this->gestionTarget('existing'));
        $service = new class(fn (): iterable => [$this->gestionSource('existing'), $this->gestionSource('new')]) extends GestionesSpService
        {
            protected function insertBatch(array $batch): void
            {
                DB::table('gestiones')->insert(array_slice($batch, 0, 1));
                throw new \RuntimeException('synthetic insert failure');
            }
        };

        try {
            $service->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
            $this->fail('Expected rollback.');
        } catch (SpSyncException $exception) {
            $this->assertSame('promotion_failed', $exception->errorCode);
        }

        $this->assertDatabaseCount('gestiones', 1);
        $this->assertDatabaseHas('gestiones', ['dni' => 'existing']);
        $this->assertDatabaseCount('sp_sync_snapshots', 0);
    }

    public function test_snapshot_restore_blocks_newer_changes_and_records_reinforced_override(): void
    {
        DB::table('gestiones')->insert($this->gestionTarget('existing'));
        $stats = (new GestionesSpService(fn (): iterable => [
            $this->gestionSource('existing'),
            $this->gestionSource('new'),
        ]))->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
        DB::table('gestiones')->where('dni', 'new')->update(['observacion' => 'later local change']);

        try {
            app(SpSyncSnapshotService::class)->restore($stats['snapshot_id'], 'INC-ROLLBACK-REVIEW');
            $this->fail('Expected newer change protection.');
        } catch (SpSyncException $exception) {
            $this->assertSame('snapshot_target_changed', $exception->errorCode);
        }
        $this->assertDatabaseHas('gestiones', ['observacion' => 'later local change']);

        app(SpSyncSnapshotService::class)->restore($stats['snapshot_id'], 'INC-ROLLBACK-APPROVED', true);

        $this->assertDatabaseCount('gestiones', 1);
        $this->assertDatabaseHas('gestiones', ['dni' => 'existing']);
        $this->assertDatabaseHas('sp_sync_snapshots', [
            'id' => $stats['snapshot_id'],
            'status' => 'restored',
            'newer_changes_authorized' => 1,
        ]);
    }

    public function test_row_locks_block_concurrent_writes_until_transaction_finishes(): void
    {
        $id = DB::table('gestiones')->insertGetId($this->gestionTarget('locked'));
        [$first, $second] = [$this->pdo(), $this->pdo()];
        $first->beginTransaction();
        $first->query("SELECT id FROM gestiones WHERE id = {$id} FOR UPDATE")->fetchAll();
        $second->exec('SET innodb_lock_wait_timeout = 1');

        try {
            $second->exec("UPDATE gestiones SET observacion = 'concurrent' WHERE id = {$id}");
            $this->fail('Expected lock wait timeout.');
        } catch (\PDOException $exception) {
            $this->assertSame('1205', (string) ($exception->errorInfo[1] ?? ''));
        } finally {
            $first->rollBack();
        }

        $this->assertNull(DB::table('gestiones')->where('id', $id)->value('observacion'));
    }

    public function test_restore_uses_the_same_period_lock_as_sync(): void
    {
        DB::table('gestiones')->insert($this->gestionTarget('existing'));
        $stats = (new GestionesSpService(fn (): iterable => [
            $this->gestionSource('existing'),
            $this->gestionSource('new'),
        ]))->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
        $lock = app(SpPeriodLock::class);
        $lock->acquire('gestiones', now('America/Lima')->setDate(2026, 11, 26)->startOfDay()->toImmutable(), now('America/Lima')->setDate(2026, 11, 27)->startOfDay()->toImmutable());

        try {
            app(SpSyncSnapshotService::class)->restore($stats['snapshot_id'], 'INC-LOCK-CHECK');
            $this->fail('Expected period overlap.');
        } catch (SpSyncException $exception) {
            $this->assertSame('period_overlap', $exception->errorCode);
        } finally {
            $lock->release();
        }
    }

    public function test_retention_and_stale_staging_cleanup_preserve_audit_metadata(): void
    {
        DB::table('gestiones')->insert($this->gestionTarget('existing'));
        $stats = (new GestionesSpService(fn (): iterable => [
            $this->gestionSource('existing'),
            $this->gestionSource('new'),
        ]))->sync('2026-11-26', '2026-11-26', policy: SpSyncPolicy::operational());
        DB::table('sp_sync_snapshots')->where('id', $stats['snapshot_id'])->update(['expires_at' => now()->subDay()]);

        $abandoned = (string) Str::uuid();
        DB::table('sp_sync_runs')->insert([
            'id' => $abandoned,
            'process' => 'llamadas',
            'sync_mode' => 'operational',
            'range_start' => '2026-11-26 00:00:00',
            'range_end' => '2026-11-27 00:00:00',
            'status' => 'extracting',
            'created_at' => now()->subHours(8),
            'updated_at' => now()->subHours(8),
        ]);
        DB::table('sp_sync_staging')->insert([
            'run_id' => $abandoned,
            'sequence' => 1,
            'payload' => json_encode(['documento' => 'synthetic'], JSON_THROW_ON_ERROR),
            'row_checksum' => str_repeat('a', 64),
        ]);

        $maintenance = app(SpSyncSnapshotService::class);
        $this->assertSame(1, $maintenance->pruneExpired());
        $cleaned = $maintenance->cleanupStaleStaging();

        $this->assertSame(['runs' => 1, 'source_rows' => 1, 'local_rows' => 0], $cleaned);
        $this->assertDatabaseHas('sp_sync_snapshots', ['id' => $stats['snapshot_id'], 'status' => 'pruned']);
        $this->assertDatabaseHas('sp_sync_runs', ['id' => $abandoned, 'status' => 'failed', 'error_code' => 'stale_staging_cleaned']);
        $this->assertDatabaseMissing('sp_sync_staging', ['run_id' => $abandoned]);
    }

    public function test_fifty_thousand_calls_support_consecutive_syncs_and_report_storage_metrics(): void
    {
        $sourceCount = 50000;
        $source = fn (bool $withExtra = false): iterable => (function () use ($sourceCount, $withExtra): \Generator {
            $limit = $sourceCount + ($withExtra ? 1 : 0);
            for ($index = 0; $index < $limit; $index++) {
                yield $this->llamadaSource($index);
            }
        })();
        gc_collect_cycles();
        memory_reset_peak_usage();
        $memoryBefore = memory_get_usage(true);
        $started = microtime(true);
        $service = new LlamadasSpService(fn (): iterable => $source());
        $first = $service->sync('2026-11-26 00:00:00', '2026-11-27 00:00:00', policy: SpSyncPolicy::operational());
        $firstSeconds = microtime(true) - $started;
        $firstPeak = memory_get_peak_usage(true);
        $firstCurrent = memory_get_usage(true);

        memory_reset_peak_usage();
        $started = microtime(true);
        $second = $service->sync('2026-11-26 00:00:00', '2026-11-27 00:00:00', policy: SpSyncPolicy::operational());
        $secondSeconds = microtime(true) - $started;
        $secondPeak = memory_get_peak_usage(true);
        $secondCurrent = memory_get_usage(true);

        memory_reset_peak_usage();
        $started = microtime(true);
        $third = (new LlamadasSpService(fn (): iterable => $source(true)))->sync(
            '2026-11-26 00:00:00',
            '2026-11-27 00:00:00',
            policy: SpSyncPolicy::operational(),
        );
        $thirdSeconds = microtime(true) - $started;
        $thirdPeak = memory_get_peak_usage(true);
        $thirdCurrent = memory_get_usage(true);
        DB::statement('ANALYZE TABLE llamadas, sp_sync_runs, sp_sync_snapshots, sp_sync_snapshot_rows');

        $sizes = DB::table('information_schema.tables')
            ->where('table_schema', 'escall_sp_test')
            ->whereIn('table_name', ['llamadas', 'sp_sync_runs', 'sp_sync_snapshots', 'sp_sync_snapshot_rows'])
            ->select('table_name')
            ->selectRaw('(data_length + index_length) as total_bytes')
            ->pluck('total_bytes', 'table_name')
            ->map(static fn ($bytes): int => (int) $bytes)
            ->all();
        $metrics = [
            'mariadb_version' => (string) DB::selectOne('SELECT VERSION() AS version')->version,
            'rows_after_third_sync' => DB::table('llamadas')->count(),
            'first_sync_seconds' => round($firstSeconds, 3),
            'unchanged_sync_seconds' => round($secondSeconds, 3),
            'growth_sync_seconds' => round($thirdSeconds, 3),
            'memory_bytes' => [
                'baseline' => $memoryBefore,
                'first_peak' => $firstPeak,
                'first_current' => $firstCurrent,
                'unchanged_peak' => $secondPeak,
                'unchanged_current' => $secondCurrent,
                'growth_peak' => $thirdPeak,
                'growth_current' => $thirdCurrent,
            ],
            'table_bytes' => $sizes,
            'snapshot_rows' => DB::table('sp_sync_snapshot_rows')->count(),
        ];
        file_put_contents(storage_path('app/sp-sync-mariadb-metrics.json'), json_encode($metrics, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        fwrite(STDOUT, "\nSP_SYNC_MARIADB_METRICS=".json_encode($metrics, JSON_THROW_ON_ERROR)."\n");

        $this->assertSame(50000, $first['insertados']);
        $this->assertSame('completed_no_changes', $second['estado']);
        $this->assertNull($second['snapshot_id']);
        $this->assertSame(50001, $third['insertados']);
        $this->assertSame(50001, DB::table('llamadas')->count());
        $this->assertSame(50000, DB::table('sp_sync_snapshot_rows')->count());
        $this->assertDatabaseCount('sp_sync_staging', 0);
        $this->assertDatabaseCount('sp_sync_local_staging', 0);
    }

    /** @param array<string,mixed> $replace */
    private function gestionSource(string $dni, array $replace = []): array
    {
        return array_merge([
            'FECHA GESTION' => '2026-11-26',
            'DNI' => $dni,
            'TELEFONO' => '999999999',
            'STATUS' => 'CONTACTO',
            'TIPIFICACION' => 'PPC',
            'OBSERVACION' => null,
            'FECHA_PAGO' => null,
            'MONTO_PAGO' => null,
            'NOMBRE' => 'Agente Ñ',
        ], $replace);
    }

    /** @return array<string,mixed> */
    private function gestionTarget(string $dni): array
    {
        return [
            'fecha_gestion' => '2026-11-26',
            'dni' => $dni,
            'telefono' => '999999999',
            'status' => 'CONTACTO',
            'tipificacion' => 'PPC',
            'nombre' => 'Agente Ñ',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }

    /** @return array<string,mixed> */
    private function llamadaSource(int $index): array
    {
        $second = $index % 86400;
        $time = gmdate('H:i:s', $second);

        return [
            'Fecha Gestión' => "2026-11-26 {$time}",
            'fecha_inicio' => "2026-11-26 {$time}",
            'fecha_final' => "2026-11-26 {$time}",
            'documento' => str_pad((string) $index, 10, '0', STR_PAD_LEFT),
            'cuenta' => "CTA-{$index}\nOP-{$index}",
            'telefono' => str_pad((string) ($index % 1000000000), 9, '0', STR_PAD_LEFT),
            'variable' => null,
            'cliente' => 'CLIENTE SINTÉTICO',
            'cartera' => 'MULTI_NOVIEMBRE_2026',
            'campana' => 'PRUEBA_LOCAL',
            'codigo_estado' => '5',
            'resultado' => 'BUZON',
            'tipo_gestion' => 'NO CONTACTO',
            'observacion' => str_repeat('observación sintética ', 8),
            'usuario' => 'MARCADOR',
        ];
    }

    private function downgradeSyncTablesToMyIsam(): void
    {
        $constraints = DB::table('information_schema.key_column_usage')
            ->where('table_schema', 'escall_sp_test')
            ->where('table_name', 'sp_sync_staging')
            ->whereNotNull('referenced_table_name')
            ->get(['CONSTRAINT_NAME as constraint_name'])
            ->pluck('constraint_name')
            ->unique()
            ->all();

        foreach ($constraints as $constraint) {
            DB::statement(sprintf('ALTER TABLE `sp_sync_staging` DROP FOREIGN KEY `%s`', $constraint));
        }

        DB::statement('ALTER TABLE `sp_sync_staging` ENGINE=MyISAM');
        DB::statement('ALTER TABLE `sp_sync_runs` ENGINE=MyISAM');
    }

    private function pdo(): PDO
    {
        return new PDO(
            'mysql:host=127.0.0.1;port=33077;dbname=escall_sp_test;charset=utf8mb4',
            'escall_test',
            'escall_test',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }
}
