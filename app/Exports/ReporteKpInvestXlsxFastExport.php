<?php

namespace App\Exports;

use App\Queries\Reportes\ReporteKpInvestQuery;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\Common\Creator\WriterFactory;

class ReporteKpInvestXlsxFastExport
{
    private const HEADERS = [
        'Fecha Gest', 'Tip.Doc', 'Num.Doc', 'Cliente', 'Teléfono', 'Acción',
        'Tipificación', 'ESTADO', 'Gestion', 'Fecha Promesa', 'Monto Promesa',
    ];

    private string $fi; // YYYY-MM-DD

    private string $ff; // YYYY-MM-DD

    public function forRange(string $fi, string $ff): self
    {
        if (! preg_match('/^\d{4}\-\d{2}\-\d{2}$/', $fi) || ! preg_match('/^\d{4}\-\d{2}\-\d{2}$/', $ff)) {
            throw new \InvalidArgumentException('Fechas inválidas. Formato esperado: YYYY-MM-DD');
        }
        if ($ff < $fi) {
            $ff = $fi;
        }

        $this->fi = $fi;
        $this->ff = $ff;

        return $this;
    }

    /** Para adjuntar en correo */
    public function toBinary(): string
    {
        $this->tuneDbForStreaming();

        $tmp = tempnam(sys_get_temp_dir(), 'kpinvest_');
        $tmpXlsx = $tmp.'.xlsx';
        @rename($tmp, $tmpXlsx);

        $this->writeToXlsx($tmpXlsx);

        $bin = file_get_contents($tmpXlsx) ?: '';
        @unlink($tmpXlsx);

        return $bin;
    }

    /** Para descargas HTTP */
    public function stream(string $filename)
    {
        $this->tuneDbForStreaming();

        return response()->streamDownload(function () {
            $tmp = tempnam(sys_get_temp_dir(), 'kpinvest_');
            $tmpXlsx = $tmp.'.xlsx';
            @rename($tmp, $tmpXlsx);

            $this->writeToXlsx($tmpXlsx);

            readfile($tmpXlsx);
            @unlink($tmpXlsx);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    private function writeToXlsx(string $path): void
    {
        $writer = WriterFactory::createFromFile($path);
        $writer->openToFile($path);

        $writer->addRow(Row::fromValues(self::HEADERS));

        $q = app(ReporteKpInvestQuery::class)->builder($this->fi, $this->ff);

        // helpers
        $txt = fn ($v) => $v === null ? '' : (string) $v;
        $dt = function ($v): string {
            if (! $v) {
                return '';
            }

            // Manual managements may have only a calendar day. Keep that
            // precision instead of inventing 00:00:00 in the XLSX.
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                return $v;
            }

            try {
                return Carbon::parse($v)->format('Y-m-d H:i:s');
            } catch (\Throwable) {
                return '';
            }
        };
        $num = function ($v) {
            if ($v === null || $v === '') {
                return null;
            }
            $v = str_replace(',', '', (string) $v);

            return is_numeric($v) ? (float) $v : null;
        };

        foreach ($q->cursor() as $r) {
            $writer->addRow(Row::fromValues([
                $dt($r->fecha_gest ?? null),
                $txt($r->tip_doc ?? ''),
                $txt($r->num_doc ?? ''),     // TEXTO (DNI/RUC)
                $txt($r->cliente ?? ''),
                $txt($r->telefono ?? ''),    // TEXTO (TEL)
                $txt($r->accion ?? ''),
                $txt($r->tipificacion ?? ''),
                $txt($r->estado ?? ''),
                $txt($r->gestion ?? ''),
                $dt($r->fecha_promesa ?? null),
                $num($r->monto_promesa ?? null),
            ]));
        }

        $writer->close();
    }

    private function tuneDbForStreaming(): void
    {
        DB::connection()->disableQueryLog();

        try {
            $pdo = DB::connection()->getPdo();
            @$pdo->setAttribute(\PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        } catch (\Throwable $e) {
        }
    }
}
