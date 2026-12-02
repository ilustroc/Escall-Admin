<?php

namespace App\Services\Cargas\SpSync;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SpSyncFreshnessGuard
{
    /** @return array<int,string> Días operativos vacíos no verificados por el proveedor. */
    public function assertRange(string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from, 'America/Lima')->startOfDay();
        $end = CarbonImmutable::parse($to, 'America/Lima')->startOfDay();
        $unverifiedEmpty = [];

        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $next = $day->addDay();

            foreach (['gestiones', 'llamadas'] as $process) {
                $run = DB::table('sp_sync_runs')
                    ->where('process', $process)
                    ->where('range_start', '<=', $day->format('Y-m-d H:i:s'))
                    ->where('range_end', '>=', $next->format('Y-m-d H:i:s'))
                    ->latest('created_at')
                    ->first();

                if ($run === null || ! in_array($run->status, ['completed', 'completed_no_changes', 'completed_cleanup_pending'], true)) {
                    throw new SpSyncException(
                        'distribution_sync_incomplete',
                        "No existe una sincronización satisfactoria más reciente de {$process} para {$day->toDateString()}; se bloqueó la distribución.",
                    );
                }

                if (
                    $run->sync_mode === SpSyncPolicy::OPERATIONAL
                    && ! (bool) $run->manifest_verified
                    && (int) $run->valid_count === 0
                    && (int) ($run->local_count ?? 0) === 0
                ) {
                    $unverifiedEmpty[] = "{$process}:{$day->toDateString()}";
                }
            }
        }

        return $unverifiedEmpty;
    }
}
