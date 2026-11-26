# Reporte KP Invest: fuentes, asignación y homologación

## Consulta única

`ReporteKpInvestQuery` es la fuente única de la pantalla, el XLSX y el correo
semanal. Une `gestiones` y `llamadas` con `UNION ALL`; cada fila conserva la
identidad interna `origen + evento_id`. Por diseño no se usa `DISTINCT`, ni se
agrupa por DNI, teléfono, fecha o tipificación.

La asignación se valida con `EXISTS` contra `data` con
`data.cartera = 'KP INVEST'`. El titular se obtiene mediante una subconsulta
determinista (menor `codigo`) para ese DNI y cartera. Así cuatro operaciones de
un DNI no multiplican una gestión: cinco eventos de origen siguen siendo cinco
filas del reporte.

`data` sigue siendo la asignación mensual disponible. No se infiere cartera
histórica ni se modifica esa tabla.

## Homologación

- Manual: la tipificación seleccionada es `gestiones.tipificacion`.
- Discador: la tipificación seleccionada es `llamadas.resultado`.
  `llamadas.tipo_gestion` se conserva como clasificación diagnóstica, pero no
  reemplaza a `resultado`: no hay una equivalencia comercial aprobada que
  permita sustituir valores distintos.
- La comparación normaliza mayúsculas, espacios externos y CR/LF. Los textos
  emitidos son exclusivamente `tipificaciones_kpinvest.tipificacion_kpinvest`
  y `tipificaciones_kpinvest.estado`, preservando el texto del catálogo.
- Un evento con una tipificación seleccionada de menos de cuatro caracteres se
  excluye. Un evento sin una fila homologada completa también se excluye; nunca
  se publica su texto original como sustituto.

El resultado de discador `BUZON` tiene una única equivalencia técnica aprobada:
se busca como `BUZON DE VOZ` en el catálogo existente. Así reutiliza
`CASILLA DE VOZ` / `NO CONTESTAN`, pero el valor original `BUZON` se conserva
para la identidad y auditoría del evento. No se insertan ni actualizan filas
en `tipificaciones_kpinvest`.

`ABANDONO` no tiene alias: continúa como tipificación pendiente de homologación,
se muestra con su frecuencia en el diagnóstico y no se exporta hasta que exista
una equivalencia aprobada en el catálogo.

## Fechas y acción

El filtro de usuario es inclusivo en ambos extremos, implementado internamente
como `[desde 00:00:00, hasta + 1 día)`. Las fechas de las manuales permanecen
con la precisión almacenada; las llamadas conservan su fecha y hora. El XLSX
no convierte una fecha de solo día en medianoche.

La columna **Acción** se deja vacía. Las tablas origen y el catálogo KP Invest
no definen un valor confiable de dirección o acción; el valor fijo anterior
`LLAMADA ENTRANTE` era incorrecto para el discador. Poblarla requiere una regla
funcional explícita.

## Diagnósticos locales y de solo lectura

```powershell
php artisan reporte:diagnostico-kp-invest --desde=2026-10-01 --hasta=2026-10-22
```

Muestra cantidades por fuente de eventos elegibles, excluidos por asignación,
código corto u homologación, posibles multiplicaciones por varias operaciones y
las tipificaciones pendientes con sus frecuencias. No muestra documentos ni
modifica registros.

El diagnóstico general de coincidencias locales se conserva:

```powershell
php artisan gestiones:diagnostico-local --desde=2026-10-01 --hasta=2026-10-22
```

## Pendientes funcionales

1. Aprobar equivalencias adicionales del catálogo, incluida una decisión
   comercial para `ABANDONO` si debe incluirse en el reporte.
2. Definir el significado comercial de la columna **Acción**.
3. Si se necesita cartera histórica, proporcionar una fuente de asignación
   versionada; la asignación mensual actual no debe reinterpretarse como
   historial.
