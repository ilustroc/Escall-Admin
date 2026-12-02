<?php

namespace App\Services\Cargas\SpSync;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class SpSyncFreshnessGuard
{
    /**
     * @param  array<int,string>  $unauditedHistorical
     * @return array<int,string> Días operativos vacíos no verificados por el proveedor.
     */
    public function assertRange(
        string $from,
        string $to,
        bool $allowPreAuditHistory = false,
        array &$unauditedHistorical = [],
    ): array {
        $start = CarbonImmutable::parse($from, 'America/Lima')->startOfDay();
        $end = CarbonImmutable::parse($to, 'America/Lima')->startOfDay();
        $unverifiedEmpty = [];
        $unauditedHistorical = [];
        $auditStart = $allowPreAuditHistory ? $this->resolveAuditStart() : null;

        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $next = $day->addDay();

            foreach (['gestiones', 'llamadas'] as $process) {
                $run = DB::table('sp_sync_runs')
                    ->where('process', $process)
                    ->where('dry_run', false)
                    ->whereNotIn('status', ['validated', 'validated_unverified'])
                    ->where('range_start', '<=', $day->format('Y-m-d H:i:s'))
                    ->where('range_end', '>=', $next->format('Y-m-d H:i:s'))
                    ->latest('created_at')
                    ->first();

                if ($run === null) {
                    if (
                        $allowPreAuditHistory
                        && $auditStart !== null
                        && $day->lessThan($auditStart)
                        && $end->greaterThanOrEqualTo($auditStart)
                    ) {
                        $unauditedHistorical[] = "{$process}:{$day->toDateString()}";

                        continue;
                    }

                    throw new SpSyncException(
                        'distribution_sync_incomplete',
                        "No existe una sincronización satisfactoria más reciente de {$process} para {$day->toDateString()}; se bloqueó la distribución.",
                    );
                }

                if (! in_array($run->status, ['completed', 'completed_no_changes', 'completed_cleanup_pending'], true)) {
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

    private function resolveAuditStart(): ?CarbonImmutable
    {
        $configured = trim((string) config('sp_sync.audit_started_at', ''));
        if ($configured !== '') {
            return CarbonImmutable::parse($configured, 'America/Lima')->startOfDay();
        }

        $earliest = DB::table('sp_sync_runs')
            ->where('dry_run', false)
            ->whereNotIn('status', ['validated', 'validated_unverified'])
            ->min('range_start');

        return $earliest !== null
            ? CarbonImmutable::parse((string) $earliest, 'America/Lima')->startOfDay()
            : null;
    }
}
