<?php

namespace App\Console\Commands;

use App\Services\Cargas\SpSync\SpSyncSnapshotService;
use Illuminate\Console\Command;

class PruneSpSyncSnapshots extends Command
{
    protected $signature = 'sp-sync:snapshots-prune {--dry-run : Solo cuenta snapshots vencidos}';

    protected $description = 'Elimina payloads vencidos de snapshots conservando sus metadatos de auditoría.';

    public function handle(SpSyncSnapshotService $snapshots): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $count = $snapshots->pruneExpired($dryRun);
        $stale = $snapshots->cleanupStaleStaging($dryRun);
        $verb = $this->option('dry-run') ? 'vencidos' : 'depurados';
        $this->info("Snapshots {$verb}: {$count}.");
        $this->info("Staging huérfano: {$stale['runs']} ejecuciones, {$stale['source_rows']} filas de origen y {$stale['local_rows']} filas locales.");

        return self::SUCCESS;
    }
}
