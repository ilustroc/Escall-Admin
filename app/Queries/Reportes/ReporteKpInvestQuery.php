<?php

namespace App\Queries\Reportes;

use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class ReporteKpInvestQuery
{
    public function count(string $from, string $to): int
    {
        return $this->builder($from, $to)->count();
    }

    /**
     * One row represents one source event, identified internally by
     * origen + evento_id. No DISTINCT or grouping is used: repeated events
     * with different source IDs are legitimate report rows.
     */
    public function builder(string $from, string $to): Builder
    {
        $events = $this->qualifiedEvents($from, $to);
        $documentLength = $this->characterLength('e.documento');

        return $events
            ->selectSub($this->kpDataSubquery('d.titular'), 'cliente')
            ->selectSub($this->catalogSubquery('tk.tipificacion_kpinvest'), 'tipificacion')
            ->selectSub($this->catalogSubquery('tk.estado'), 'estado')
            ->selectRaw("\n                e.origen,\n                e.evento_id,\n                e.fecha_gestion AS fecha_gest,\n                CASE\n                    WHEN {$documentLength} = 8 THEN 'DNI'\n                    WHEN {$documentLength} = 11 THEN 'RUC'\n                    ELSE 'DNI'\n                END AS tip_doc,\n                COALESCE(e.documento, '') AS num_doc,\n                COALESCE(e.telefono, '') AS telefono,\n                '' AS accion,\n                e.observacion AS gestion,\n                e.fecha_pago AS fecha_promesa,\n                e.monto_pago AS monto_promesa\n            ")
            ->orderBy('e.fecha_gestion')
            ->orderBy('e.origen')
            ->orderBy('e.evento_id');
    }

    /**
     * Read-only quality metrics for the same sources and assignment rules used
     * by the report. Counts deliberately remain aggregate-only.
     *
     * @return array<string, mixed>
     */
    public function diagnostics(string $from, string $to): array
    {
        $assigned = $this->assignedEvents($from, $to);
        $short = (clone $assigned)->whereRaw($this->selectedTypeLength().' < 4');
        $notHomologated = (clone $assigned)
            ->whereRaw($this->selectedTypeLength().' >= 4')
            ->whereNotExists($this->catalogSubquery('1'));
        $unassigned = $this->baseEvents($from, $to)
            ->whereNotExists($this->kpDataSubquery('1'));
        $multipleAssignments = $this->baseEvents($from, $to)
            ->whereExists(function (Builder $query): void {
                $query->selectRaw('1')
                    ->from('data as d')
                    ->whereColumn('d.dni', 'e.documento')
                    ->where('d.cartera', 'KP INVEST')
                    ->groupBy('d.dni')
                    ->havingRaw('COUNT(*) > 1');
            });
        $final = $this->qualifiedEvents($from, $to);

        return [
            'asignadas' => $this->countsBySource($assigned),
            'excluidas_cortas' => $this->countsBySource($short),
            'excluidas_sin_homologacion' => $this->countsBySource($notHomologated),
            'excluidas_sin_asignacion' => $this->countsBySource($unassigned),
            'posibles_multiplicaciones_asignacion' => $this->countsBySource($multipleAssignments),
            'finales' => $this->countsBySource($final),
            'total_final' => (clone $final)->count(),
            'pendientes_homologacion' => (clone $notHomologated)
                ->select('e.origen', 'e.tipificacion_original')
                ->selectRaw('COUNT(*) as total')
                ->groupBy('e.origen', 'e.tipificacion_original')
                ->orderBy('e.origen')
                ->orderByDesc('total')
                ->get(),
        ];
    }

    private function qualifiedEvents(string $from, string $to): Builder
    {
        return $this->assignedEvents($from, $to)
            ->whereRaw($this->selectedTypeLength().' >= 4')
            ->whereExists($this->catalogSubquery('1'));
    }

    private function assignedEvents(string $from, string $to): Builder
    {
        return $this->baseEvents($from, $to)
            ->whereExists($this->kpDataSubquery('1'));
    }

    private function baseEvents(string $from, string $to): Builder
    {
        return DB::query()->fromSub($this->sources($from, $to), 'e');
    }

    /** @return Builder<array<string, mixed>> */
    private function sources(string $from, string $to): Builder
    {
        $endExclusive = Carbon::parse($to)->addDay()->startOfDay()->toDateTimeString();
        $manual = DB::table('gestiones as g')->selectRaw("\n            'MANUAL' AS origen,\n            g.id AS evento_id,\n            g.fecha_gestion,\n            TRIM(g.dni) AS documento,\n            g.telefono,\n            g.tipificacion AS tipificacion_original,\n            g.tipificacion AS tipificacion_catalogo,\n            NULL AS tipificacion_alternativa,\n            g.observacion,\n            g.fecha_pago,\n            g.monto_pago\n        ")
            // Semi-open interval works for DATE and legacy DATETIME schemas.
            ->where('g.fecha_gestion', '>=', $from)
            ->where('g.fecha_gestion', '<', $endExclusive);
        // Approved technical alias: preserve the source value for diagnostics, but
        // resolve the dialer result BUZON through the existing BUZON DE VOZ catalog row.
        $dialerCatalogType = "CASE WHEN {$this->normalized('l.resultado')} = 'BUZON' THEN 'BUZON DE VOZ' ELSE l.resultado END";
        $dialer = DB::table('llamadas as l')->selectRaw("\n            'DISCADOR' AS origen,\n            l.id AS evento_id,\n            l.fecha_gestion,\n            TRIM(l.documento) AS documento,\n            l.telefono,\n            l.resultado AS tipificacion_original,\n            {$dialerCatalogType} AS tipificacion_catalogo,\n            l.tipo_gestion AS tipificacion_alternativa,\n            l.observacion,\n            NULL AS fecha_pago,\n            NULL AS monto_pago\n        ")
            // fecha_gestion is DATETIME in the dialer source.
            ->where('l.fecha_gestion', '>=', $from.' 00:00:00')
            ->where('l.fecha_gestion', '<', $endExclusive);

        return $manual->unionAll($dialer);
    }

    /** @return Builder<array<string, mixed>> */
    private function kpDataSubquery(string $select): Builder
    {
        return DB::table('data as d')
            ->selectRaw($select)
            ->whereColumn('d.dni', 'e.documento')
            ->where('d.cartera', 'KP INVEST')
            ->orderBy('d.codigo')
            ->limit(1);
    }

    /** @return Builder<array<string, mixed>> */
    private function catalogSubquery(string $select): Builder
    {
        return DB::table('tipificaciones_kpinvest as tk')
            ->selectRaw($select)
            ->whereRaw($this->normalized('tk.tipificacion').' = '.$this->normalized('e.tipificacion_catalogo'))
            ->whereNotNull('tk.tipificacion_kpinvest')
            ->whereNotNull('tk.estado')
            ->whereRaw($this->characterLength('TRIM(tk.tipificacion_kpinvest)').' > 0')
            ->whereRaw($this->characterLength('TRIM(tk.estado)').' > 0')
            ->orderBy('tk.id')
            ->limit(1);
    }

    private function selectedTypeLength(): string
    {
        return $this->characterLength("TRIM(COALESCE(e.tipificacion_original, ''))");
    }

    private function normalized(string $column): string
    {
        return "REPLACE(REPLACE(UPPER(TRIM({$column})), CHAR(13), ''), CHAR(10), '')";
    }

    private function characterLength(string $expression): string
    {
        // SQLite is used exclusively by the isolated test suite; MariaDB/MySQL
        // uses CHAR_LENGTH as required by the business rule.
        $function = DB::connection()->getDriverName() === 'sqlite' ? 'LENGTH' : 'CHAR_LENGTH';

        return "{$function}({$expression})";
    }

    /** @return array{MANUAL:int,DISCADOR:int} */
    private function countsBySource(Builder $query): array
    {
        $counts = (clone $query)
            ->select('e.origen')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('e.origen')
            ->pluck('total', 'origen');

        return [
            'MANUAL' => (int) ($counts['MANUAL'] ?? 0),
            'DISCADOR' => (int) ($counts['DISCADOR'] ?? 0),
        ];
    }
}
