<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DiagnosticoGestionesLocal extends Command
{
    protected $signature = 'gestiones:diagnostico-local
                            {--desde= : Fecha inicial inclusiva (YYYY-MM-DD)}
                            {--hasta= : Fecha final inclusiva (YYYY-MM-DD)}';

    protected $description = 'Muestra métricas de auditoría de gestiones usando exclusivamente la base local predeterminada.';

    public function handle(): int
    {
        try {
            [$from, $to] = $this->range();
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        /** @var ConnectionInterface $db */
        $db = DB::connection(); // Never uses the named remote `sp` connection.
        $exclusiveTo = $to->addDay()->toDateString();
        $base = fn (): Builder => $db->table('gestiones as g')
            ->where('g.fecha_gestion', '>=', $from->toDateString())
            ->where('g.fecha_gestion', '<', $exclusiveTo);

        $withData = fn (): Builder => $base()->whereExists(function (Builder $query): void {
            $query->selectRaw('1')
                ->from('data as d')
                ->whereColumn('d.dni', 'g.dni');
        });
        $withoutData = fn (): Builder => $base()->whereNotExists(function (Builder $query): void {
            $query->selectRaw('1')
                ->from('data as d')
                ->whereColumn('d.dni', 'g.dni');
        });

        $total = $base()->count();
        $uniqueDni = $base()->distinct()->count('g.dni');
        $lastLoad = $base()->max('g.created_at');
        $matching = $withData()->count();
        $missing = $withoutData()->count();

        $this->info("Diagnóstico local de gestiones: {$from->toDateString()} a {$to->toDateString()} (inclusive)");
        $this->table(['Métrica', 'Total'], [
            ['Gestiones locales', $total],
            ['DNI únicos', $uniqueDni],
            ['Fecha de última carga', $lastLoad ?? 'Sin registros'],
            ['Gestiones con DNI en data', $matching],
            ['Gestiones sin DNI en data', $missing],
        ]);

        $perDay = $base()
            ->selectRaw('DATE(g.fecha_gestion) as fecha, COUNT(*) as gestiones, COUNT(DISTINCT g.dni) as dni_unicos')
            ->groupByRaw('DATE(g.fecha_gestion)')
            ->orderBy('fecha')
            ->get();
        $this->line('Totales por fecha:');
        $this->table(['Fecha', 'Gestiones', 'DNI únicos'], $perDay->map(fn ($row) => [
            $row->fecha,
            $row->gestiones,
            $row->dni_unicos,
        ])->all());

        // COUNT(DISTINCT g.id) avoids counting the same gestion several times
        // inside a cartera when a DNI owns several operations.
        $byPortfolio = $base()
            ->join('data as d', 'd.dni', '=', 'g.dni')
            ->selectRaw("COALESCE(d.cartera, 'SIN CARTERA') as cartera, COUNT(DISTINCT g.id) as gestiones, COUNT(DISTINCT g.dni) as dni_unicos")
            ->groupBy('d.cartera')
            ->orderBy('cartera')
            ->get();
        $this->line('Distribución por cartera (gestiones y DNI distintos):');
        $this->table(['Cartera', 'Gestiones', 'DNI únicos'], $byPortfolio->map(fn ($row) => [
            $row->cartera,
            $row->gestiones,
            $row->dni_unicos,
        ])->all());

        $kpRows = $base()
            ->join('data as d', 'd.dni', '=', 'g.dni')
            ->where('d.cartera', 'KP INVEST');
        $kpRowsTotal = (clone $kpRows)->count();
        $kpUniqueGestiones = (clone $kpRows)->distinct()->count('g.id');
        $kpUniqueDni = (clone $kpRows)->distinct()->count('g.dni');
        $multipliedGestiones = (clone $kpRows)
            ->select('g.id')
            ->groupBy('g.id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();

        $this->line('KP INVEST (según la cartera actual en data):');
        $this->table(['Métrica', 'Total'], [
            ['Filas del join actual', $kpRowsTotal],
            ['Gestiones únicas', $kpUniqueGestiones],
            ['DNI únicos', $kpUniqueDni],
            ['Gestiones multiplicadas por varias operaciones', $multipliedGestiones],
        ]);

        if (Schema::hasColumn('data', 'dni_normalizado')) {
            $this->warn('La tabla data tiene dni_normalizado; este diagnóstico y el reporte vigente comparan actualmente g.dni con d.dni de forma exacta.');
        }

        return self::SUCCESS;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function range(): array
    {
        $from = $this->strictDate((string) ($this->option('desde') ?? now('America/Lima')->toDateString()), 'desde');
        $to = $this->strictDate((string) ($this->option('hasta') ?? $from->toDateString()), 'hasta');

        if ($to->lessThan($from)) {
            throw new \InvalidArgumentException('--hasta no puede ser anterior a --desde.');
        }

        return [$from, $to];
    }

    private function strictDate(string $value, string $option): CarbonImmutable
    {
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, 'America/Lima');
        $errors = CarbonImmutable::getLastErrors();

        if (
            $date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d') !== $value
        ) {
            throw new \InvalidArgumentException("--{$option} debe tener formato YYYY-MM-DD.");
        }

        return $date;
    }
}
