<?php

namespace App\Console\Commands;

use App\Services\Cargas\SpSync\SpSyncSnapshotService;
use Illuminate\Console\Command;

class RestoreSpSyncSnapshot extends Command
{
    protected $signature = 'sp-sync:snapshot-restore
                            {snapshot : UUID del snapshot}
                            {--reference= : Ticket o referencia técnica auditable}
                            {--confirm= : Confirmación literal RESTAURAR-PERIODO}
                            {--allow-newer-changes : Permite sobrescribir cambios posteriores tras revisión manual}
                            {--confirm-newer-changes= : Confirmación literal SOBRESCRIBIR-CAMBIOS-POSTERIORES}';

    protected $description = 'Restaura transaccionalmente un periodo desde un snapshot de sincronización.';

    public function handle(SpSyncSnapshotService $snapshots): int
    {
        if ($this->option('confirm') !== 'RESTAURAR-PERIODO') {
            $this->error('Debe indicar --confirm=RESTAURAR-PERIODO.');

            return self::INVALID;
        }

        $allowNewerChanges = (bool) $this->option('allow-newer-changes');
        if ($allowNewerChanges && $this->option('confirm-newer-changes') !== 'SOBRESCRIBIR-CAMBIOS-POSTERIORES') {
            $this->error('La autorización reforzada requiere --confirm-newer-changes=SOBRESCRIBIR-CAMBIOS-POSTERIORES.');

            return self::INVALID;
        }
        if (! $allowNewerChanges && $this->option('confirm-newer-changes') !== null) {
            $this->error('--confirm-newer-changes requiere --allow-newer-changes.');

            return self::INVALID;
        }

        try {
            $result = $snapshots->restore(
                (string) $this->argument('snapshot'),
                (string) $this->option('reference'),
                $allowNewerChanges,
            );
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Snapshot {$result['snapshot_id']} restaurado: {$result['restored']} filas en {$result['process']}.");

        return self::SUCCESS;
    }
}
