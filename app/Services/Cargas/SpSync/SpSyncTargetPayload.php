<?php

namespace App\Services\Cargas\SpSync;

final class SpSyncTargetPayload
{
    /** @return array<string,mixed> */
    public static function gestion(object $row): array
    {
        return [
            'fecha_gestion' => substr((string) $row->fecha_gestion, 0, 10),
            'dni' => (string) $row->dni,
            'telefono' => $row->telefono === null ? null : (string) $row->telefono,
            'status' => $row->status === null ? null : (string) $row->status,
            'tipificacion' => $row->tipificacion === null ? null : (string) $row->tipificacion,
            'observacion' => $row->observacion === null ? null : (string) $row->observacion,
            'fecha_pago' => $row->fecha_pago === null ? null : substr((string) $row->fecha_pago, 0, 10),
            'monto_pago' => $row->monto_pago === null ? null : (int) $row->monto_pago,
            'nombre' => $row->nombre === null ? null : (string) $row->nombre,
        ];
    }

    /** @return array<string,mixed> */
    public static function llamada(object $row): array
    {
        $payload = [];

        foreach (self::llamadaColumns() as $column) {
            $value = $row->{$column};
            $payload[$column] = $value === null ? null : (string) $value;
        }

        foreach (['fecha_gestion', 'fecha_inicio', 'fecha_final'] as $dateColumn) {
            if ($payload[$dateColumn] !== null) {
                $payload[$dateColumn] = substr($payload[$dateColumn], 0, 19);
            }
        }

        return $payload;
    }

    /** @return array<int,string> */
    public static function llamadaColumns(): array
    {
        return [
            'fecha_gestion', 'fecha_inicio', 'fecha_final', 'documento', 'cuenta', 'telefono',
            'variable', 'cliente', 'cartera', 'campana', 'codigo_estado', 'resultado',
            'tipo_gestion', 'observacion', 'usuario',
        ];
    }
}
