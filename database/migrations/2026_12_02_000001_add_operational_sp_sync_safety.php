<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->ensureTransactionalEngines();
        $this->addOperationalColumnsToSyncRuns();

        if (! Schema::hasTable('sp_sync_local_staging')) {
            Schema::create('sp_sync_local_staging', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->id();
                $table->uuid('run_id');
                $table->unsignedBigInteger('sequence');
                $table->json('payload');
                $table->string('row_checksum', 64);
                $table->unique(['run_id', 'sequence'], 'sp_sync_local_stage_run_seq_uq');
                $table->index(['run_id', 'row_checksum'], 'sp_sync_local_stage_hash_idx');
                $table->foreign('run_id')->references('id')->on('sp_sync_runs')->cascadeOnDelete();
            });
        } else {
            $this->ensureExistingTableEngineInnoDb('sp_sync_local_staging');
        }

        if (! Schema::hasTable('sp_sync_snapshots')) {
            Schema::create('sp_sync_snapshots', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->uuid('id')->primary();
                $table->uuid('run_id')->index();
                $table->string('process', 50);
                $table->dateTime('range_start');
                $table->dateTime('range_end');
                $table->unsignedBigInteger('record_count');
                $table->string('checksum', 64);
                $table->string('status', 30)->default('available')->index();
                $table->timestamp('backed_up_at');
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamp('restored_at')->nullable();
                $table->string('restore_reference', 255)->nullable();
                $table->unsignedBigInteger('pre_restore_count')->nullable();
                $table->string('pre_restore_checksum', 64)->nullable();
                $table->boolean('newer_changes_authorized')->default(false);
                $table->timestamps();
                $table->foreign('run_id')->references('id')->on('sp_sync_runs')->cascadeOnDelete();
            });
        } else {
            $this->ensureExistingTableEngineInnoDb('sp_sync_snapshots');
        }

        if (! Schema::hasTable('sp_sync_snapshot_rows')) {
            Schema::create('sp_sync_snapshot_rows', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->id();
                $table->uuid('snapshot_id');
                $table->unsignedBigInteger('sequence');
                $table->json('payload');
                $table->string('row_checksum', 64);
                $table->unique(['snapshot_id', 'sequence'], 'sp_sync_snapshot_rows_seq_uq');
                $table->index(['snapshot_id', 'row_checksum'], 'sp_sync_snapshot_rows_hash_idx');
                $table->foreign('snapshot_id')->references('id')->on('sp_sync_snapshots')->cascadeOnDelete();
            });
        } else {
            $this->ensureExistingTableEngineInnoDb('sp_sync_snapshot_rows');
        }

        if (! Schema::hasTable('sp_sync_report_deliveries')) {
            Schema::create('sp_sync_report_deliveries', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->date('report_date')->primary();
                $table->uuid('sync_run_id')->nullable();
                $table->string('status', 20);
                $table->timestamp('sent_at')->nullable();
                $table->string('error_code', 80)->nullable();
                $table->unsignedInteger('attempts')->default(0);
                $table->timestamp('last_attempt_at')->nullable();
                $table->boolean('manual_retry_authorized')->default(false);
                $table->timestamps();
            });
        } else {
            $this->ensureExistingTableEngineInnoDb('sp_sync_report_deliveries');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sp_sync_report_deliveries');
        Schema::dropIfExists('sp_sync_snapshot_rows');
        Schema::dropIfExists('sp_sync_snapshots');
        Schema::dropIfExists('sp_sync_local_staging');

        $columnsToDrop = array_values(array_filter([
            'sync_mode',
            'dry_run',
            'source_attempts',
            'local_count',
            'missing_count',
            'added_count',
            'local_checksum',
            'source_loss_authorized',
            'change_reference',
            'snapshot_id',
        ], static fn (string $column): bool => Schema::hasColumn('sp_sync_runs', $column)));

        if ($columnsToDrop !== []) {
            Schema::table('sp_sync_runs', function (Blueprint $table) use ($columnsToDrop): void {
                $table->dropColumn($columnsToDrop);
            });
        }
    }

    private function addOperationalColumnsToSyncRuns(): void
    {
        $definitions = [
            'sync_mode' => static fn (Blueprint $table) => $table->string('sync_mode', 20)->default('manifest')->after('process'),
            'dry_run' => static fn (Blueprint $table) => $table->boolean('dry_run')->default(false)->after('sync_mode'),
            'source_attempts' => static fn (Blueprint $table) => $table->unsignedSmallInteger('source_attempts')->default(0)->after('empty_replacement_authorized'),
            'local_count' => static fn (Blueprint $table) => $table->unsignedBigInteger('local_count')->nullable()->after('valid_count'),
            'missing_count' => static fn (Blueprint $table) => $table->unsignedBigInteger('missing_count')->nullable()->after('local_count'),
            'added_count' => static fn (Blueprint $table) => $table->unsignedBigInteger('added_count')->nullable()->after('missing_count'),
            'local_checksum' => static fn (Blueprint $table) => $table->string('local_checksum', 64)->nullable()->after('actual_checksum'),
            'source_loss_authorized' => static fn (Blueprint $table) => $table->boolean('source_loss_authorized')->default(false)->after('manifest_verified'),
            'change_reference' => static fn (Blueprint $table) => $table->string('change_reference', 255)->nullable()->after('source_loss_authorized'),
            'snapshot_id' => static fn (Blueprint $table) => $table->uuid('snapshot_id')->nullable()->after('change_reference'),
        ];

        $missing = [];
        foreach ($definitions as $column => $define) {
            if (! Schema::hasColumn('sp_sync_runs', $column)) {
                $missing[$column] = $define;
            }
        }

        if ($missing === []) {
            return;
        }

        Schema::table('sp_sync_runs', function (Blueprint $table) use ($missing): void {
            foreach ($missing as $define) {
                $define($table);
            }
        });
    }

    private function ensureExistingTableEngineInnoDb(string $table): void
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $schema = $connection->getDatabaseName();
        $engine = DB::table('information_schema.tables')
            ->where('table_schema', $schema)
            ->where('table_name', $table)
            ->value('ENGINE');

        if ($engine !== null && strcasecmp((string) $engine, 'InnoDB') !== 0) {
            $this->assertInnoDbIndexCompatibility($schema, $table);
            DB::statement(sprintf('ALTER TABLE `%s` ENGINE=InnoDB', $table));
        }
    }

    /**
     * DDL (ALTER TABLE / CREATE TABLE) commits implicitly in MariaDB/MySQL, so
     * every engine, index, foreign-key, and orphan-row preflight check must pass
     * before executing any schema change.
     */
    private function ensureTransactionalEngines(): void
    {
        $connection = DB::connection();
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $schema = $connection->getDatabaseName();
        $requiredTables = ['gestiones', 'llamadas', 'sp_sync_runs', 'sp_sync_staging'];
        $engines = DB::table('information_schema.tables')
            ->where('table_schema', $schema)
            ->whereIn('table_name', $requiredTables)
            ->get(['TABLE_NAME as table_name', 'ENGINE as engine'])
            ->pluck('engine', 'table_name')
            ->all();

        foreach ($requiredTables as $table) {
            if (! array_key_exists($table, $engines)) {
                throw new RuntimeException("Falta la tabla requerida {$table} antes de migrar a InnoDB.");
            }
        }

        foreach ($requiredTables as $table) {
            if (strcasecmp((string) $engines[$table], 'InnoDB') !== 0) {
                $this->assertInnoDbIndexCompatibility($schema, $table);
            }
        }

        $this->assertForeignKeyColumnCompatibility($schema);
        $hasStagingForeignKey = $this->hasStagingRunForeignKey($schema);

        if (! $hasStagingForeignKey) {
            $orphanCount = DB::table('sp_sync_staging as staging')
                ->leftJoin('sp_sync_runs as runs', 'runs.id', '=', 'staging.run_id')
                ->whereNull('runs.id')
                ->count();

            if ($orphanCount > 0) {
                throw new RuntimeException(
                    "Se detectaron {$orphanCount} filas huérfanas en sp_sync_staging sin padre en sp_sync_runs; depúrelas antes de convertir a InnoDB."
                );
            }
        }

        foreach (['sp_sync_runs', 'sp_sync_staging', 'gestiones', 'llamadas'] as $table) {
            if (strcasecmp((string) $engines[$table], 'InnoDB') === 0) {
                continue;
            }

            $beforeCount = DB::table($table)->count();
            DB::statement(sprintf('ALTER TABLE `%s` ENGINE=InnoDB', $table));
            $afterCount = DB::table($table)->count();

            if ($beforeCount !== $afterCount) {
                throw new RuntimeException(
                    "Conteo inesperado tras convertir {$table} a InnoDB ({$beforeCount} vs {$afterCount})."
                );
            }
        }

        if (! $hasStagingForeignKey) {
            Schema::table('sp_sync_staging', function (Blueprint $table): void {
                $table->foreign('run_id', 'sp_sync_staging_run_id_foreign')
                    ->references('id')
                    ->on('sp_sync_runs')
                    ->cascadeOnDelete();
            });
        }
    }

    private function assertInnoDbIndexCompatibility(string $schema, string $table): void
    {
        $columns = DB::table('information_schema.columns')
            ->where('table_schema', $schema)
            ->where('table_name', $table)
            ->get([
                'COLUMN_NAME as column_name',
                'DATA_TYPE as data_type',
                'CHARACTER_MAXIMUM_LENGTH as character_maximum_length',
                'CHARACTER_OCTET_LENGTH as character_octet_length',
                'EXTRA as extra',
            ])
            ->keyBy('column_name');

        $statistics = DB::table('information_schema.statistics')
            ->where('table_schema', $schema)
            ->where('table_name', $table)
            ->orderBy('INDEX_NAME')
            ->orderBy('SEQ_IN_INDEX')
            ->get([
                'INDEX_NAME as index_name',
                'SEQ_IN_INDEX as seq_in_index',
                'COLUMN_NAME as column_name',
                'SUB_PART as sub_part',
                'INDEX_TYPE as index_type',
            ]);

        $indexBytes = [];
        foreach ($statistics as $stat) {
            $column = $columns->get($stat->column_name);
            if ($column === null) {
                continue;
            }

            if (str_contains(strtolower((string) $column->extra), 'auto_increment') && (int) $stat->seq_in_index !== 1) {
                throw new RuntimeException(
                    "El índice {$stat->index_name} de {$table} tiene AUTO_INCREMENT fuera de la primera columna y no es compatible con InnoDB."
                );
            }

            if (in_array(strtoupper((string) $stat->index_type), ['BTREE', 'HASH'], true)) {
                $bytes = $this->estimateIndexColumnBytes($column, $stat->sub_part !== null ? (int) $stat->sub_part : null);
                $indexBytes[$stat->index_name] = ($indexBytes[$stat->index_name] ?? 0) + $bytes;
            }
        }

        foreach ($indexBytes as $indexName => $bytes) {
            if ($bytes > 3072) {
                throw new RuntimeException(
                    "El índice {$indexName} de {$table} estima {$bytes} bytes y supera el límite de 3072 bytes de InnoDB."
                );
            }
        }
    }

    private function estimateIndexColumnBytes(object $column, ?int $subPart): int
    {
        if ($subPart !== null) {
            $perChar = $column->character_maximum_length
                ? max(1, (int) ceil((int) $column->character_octet_length / max(1, (int) $column->character_maximum_length)))
                : 4;

            return $subPart * $perChar;
        }

        if ($column->character_octet_length !== null) {
            return (int) $column->character_octet_length;
        }

        return match (strtolower((string) $column->data_type)) {
            'tinyint' => 1,
            'smallint' => 2,
            'mediumint' => 3,
            'int', 'integer', 'float', 'date' => 4,
            'bigint', 'double', 'datetime', 'timestamp' => 8,
            default => 16,
        };
    }

    private function assertForeignKeyColumnCompatibility(string $schema): void
    {
        $parent = DB::table('information_schema.columns')
            ->where('table_schema', $schema)
            ->where('table_name', 'sp_sync_runs')
            ->where('column_name', 'id')
            ->first([
                'COLUMN_TYPE as column_type',
                'CHARACTER_SET_NAME as character_set_name',
                'COLLATION_NAME as collation_name',
            ]);

        $child = DB::table('information_schema.columns')
            ->where('table_schema', $schema)
            ->where('table_name', 'sp_sync_staging')
            ->where('column_name', 'run_id')
            ->first([
                'COLUMN_TYPE as column_type',
                'CHARACTER_SET_NAME as character_set_name',
                'COLLATION_NAME as collation_name',
            ]);

        if ($parent === null || $child === null) {
            throw new RuntimeException('Faltan columnas clave entre sp_sync_runs.id y sp_sync_staging.run_id.');
        }

        if (
            $parent->column_type !== $child->column_type
            || $parent->character_set_name !== $child->character_set_name
            || $parent->collation_name !== $child->collation_name
        ) {
            throw new RuntimeException(
                'Las columnas sp_sync_runs.id y sp_sync_staging.run_id no son compatibles para clave foránea en InnoDB.'
            );
        }
    }

    private function hasStagingRunForeignKey(string $schema): bool
    {
        return DB::table('information_schema.key_column_usage')
            ->where('table_schema', $schema)
            ->where('table_name', 'sp_sync_staging')
            ->where('column_name', 'run_id')
            ->where('referenced_table_name', 'sp_sync_runs')
            ->where('referenced_column_name', 'id')
            ->exists();
    }
};
