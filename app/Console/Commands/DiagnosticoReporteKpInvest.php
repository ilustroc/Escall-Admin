<?php

namespace App\Console\Commands;

use App\Queries\Reportes\ReporteKpInvestQuery;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class DiagnosticoReporteKpInvest extends Command
{
    protected $signature = 'reporte:diagnostico-kp-invest
                            {--desde= : Fecha inicial inclusiva (YYYY-MM-DD)}
                            {--hasta= : Fecha final inclusiva (YYYY-MM-DD)}';

    protected $description = 'Audita, sin modificar datos, la calidad de fuentes, asignación y homologación del reporte KP Invest.';

    public function handle(ReporteKpInvestQuery $reporte): int
    {
        try {
            [$from, $to] = $this->range();
        } catch (\InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $diagnostic = $reporte->diagnostics($from->toDateString(), $to->toDateString());
        $this->info("Diagnóstico KP Invest: {$from->toDateString()} a {$to->toDateString()} (inclusive)");
        $this->table(['Métrica', 'Manual', 'Discador'], [
            ['Elegibles por asignación KP Invest', ...$this->sourceCounts($diagnostic['asignadas'])],
            ['Excluidas: tipificación menor de 4 caracteres', ...$this->sourceCounts($diagnostic['excluidas_cortas'])],
            ['Excluidas: sin homologación', ...$this->sourceCounts($diagnostic['excluidas_sin_homologacion'])],
            ['Excluidas: sin asignación KP Invest', ...$this->sourceCounts($diagnostic['excluidas_sin_asignacion'])],
            ['Posibles multiplicaciones por varias operaciones', ...$this->sourceCounts($diagnostic['posibles_multiplicaciones_asignacion'])],
            ['Total final del reporte', ...$this->sourceCounts($diagnostic['finales'])],
        ]);
        $this->line("Total final del reporte: {$diagnostic['total_final']}");

        $pending = $diagnostic['pendientes_homologacion'];
        if ($pending->isEmpty()) {
            $this->info('No hay tipificaciones pendientes de homologación en el rango.');

            return self::SUCCESS;
        }

        $this->warn('Tipificaciones pendientes de homologación (resultado seleccionado; no se muestran documentos):');
        $this->table(['Origen', 'Tipificación', 'Cantidad'], $pending->map(fn ($row) => [
            $row->origen,
            $row->tipificacion_original,
            $row->total,
        ])->all());

        return self::SUCCESS;
    }

    /** @param array{MANUAL:int,DISCADOR:int} $counts */
    private function sourceCounts(array $counts): array
    {
        return [$counts['MANUAL'], $counts['DISCADOR']];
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
