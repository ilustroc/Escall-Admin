<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sp_sync_runs', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->uuid('id')->primary();
            $table->string('process', 50);
            $table->dateTime('range_start');
            $table->dateTime('range_end');
            $table->unsignedBigInteger('expected_count')->nullable();
            $table->string('expected_checksum', 64)->nullable();
            $table->string('actual_checksum', 64)->nullable();
            $table->string('manifest_reference', 255)->nullable();
            $table->boolean('manifest_verified')->default(false);
            $table->boolean('empty_replacement_authorized')->default(false);
            $table->unsignedBigInteger('fetched_count')->default(0);
            $table->unsignedBigInteger('valid_count')->default(0);
            $table->unsignedBigInteger('rejected_count')->default(0);
            $table->unsignedBigInteger('replaced_count')->default(0);
            $table->unsignedBigInteger('promoted_count')->default(0);
            $table->string('status', 40)->index();
            $table->unsignedBigInteger('duration_ms')->default(0);
            $table->string('error_code', 80)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->timestamps();

            $table->index(['process', 'range_start', 'range_end'], 'sp_sync_runs_period_idx');
        });

        Schema::create('sp_sync_staging', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->id();
            $table->uuid('run_id');
            $table->unsignedBigInteger('sequence');
            $table->json('payload');
            $table->string('row_checksum', 64);

            $table->unique(['run_id', 'sequence'], 'sp_sync_staging_run_sequence_uq');
            $table->index(['run_id', 'row_checksum'], 'sp_sync_staging_checksum_idx');
            $table->foreign('run_id')->references('id')->on('sp_sync_runs')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sp_sync_staging');
        Schema::dropIfExists('sp_sync_runs');
    }
};
