# Contrato de seguridad para sincronizaciones SP

## Modos de sincronización

El pipeline admite dos políticas explícitas. Ninguna de ellas elimina datos antes
de terminar la extracción, el mapeo, la validación de rango y el staging.

### `manifest`

Es el modo cerrado y predeterminado. Una promoción requiere un manifiesto
autoritativo e independiente de la extracción con total esperado, referencia
auditable y, opcionalmente, checksum SHA-256. El resultado se registra con
`manifest_verified=true`.

Un conteo obtenido repitiendo el mismo procedimiento no es un manifiesto y no
debe pasarse como tal. Sin manifiesto, este modo solo permite `--dry-run`.

### `operational`

Es la alternativa para Gesthor mientras no exista un manifiesto independiente.
Debe habilitarse simultáneamente con:

```dotenv
SP_SYNC_MODE=operational
SP_SYNC_OPERATIONAL_ENABLED=true
```

El scheduler pasa `--mode=operational` de forma explícita. Esta modalidad:

1. extrae el procedimiento por streaming y lotes de 2.000;
2. reintenta desde cero una lectura interrumpida, con límite configurable;
3. valida todas las filas y el periodo solicitado;
4. calcula un checksum local que conserva la multiplicidad;
5. compara cantidad y multiconjunto completo contra el periodo local;
6. bloquea un vacío cuando existen filas locales;
7. bloquea cualquier reducción o desaparición, aunque el total remoto sea mayor;
8. crea y verifica un snapshot del periodo anterior dentro de la transacción;
9. reemplaza e inserta dentro de esa misma transacción;
10. registra siempre `manifest_verified=false`.

El checksum local demuestra que el contenido procesado no cambió dentro del
pipeline. No demuestra que Gesthor haya entregado todo el universo.

## Cambios legítimos que eliminan filas

Una corrección confirmada por el proveedor que modifique o elimine filas debe
revisarse antes de promoverse. El operador autorizado puede ejecutar un solo día
con los tres parámetros siguientes:

```shell
--allow-source-loss \
--confirm-source-loss=REEMPLAZAR-CON-PERDIDAS \
--change-reference=INC-2026-XXXX
```

La referencia no puede contener datos personales. La autorización queda en
`sp_sync_runs`. Ni siquiera esta autorización permite vaciar un periodo con datos
locales en modo operativo.

## Respuesta vacía

- Operational + datos locales: se detiene con
  `operational_empty_source_with_local_data`.
- Operational + periodo local vacío: se registra `completed_no_changes`.
- Manifest: un vacío solo se promueve con total autoritativo cero,
  `--allow-empty` y `--confirm-empty=ELIMINAR-SIN-ORIGEN`.

## Checksum `sp-sync-sha256-v1`

Cada fila mapeada se serializa como JSON UTF-8 con claves ordenadas y se calcula
su SHA-256. Los hashes se ordenan y el checksum final es el SHA-256 de cada hash
seguido de `\n`. Dos filas idénticas aportan dos veces su hash.

## Snapshots y restauración

`sp_sync_snapshots` conserva metadatos; `sp_sync_snapshot_rows` conserva el
payload recuperable. El snapshot se verifica antes del borrado local y la
creación del snapshot, el reemplazo y la auditoría comparten una transacción.
La restauración recupera el **contenido operativo** del periodo (mismos campos
de negocio) regenerando `id` autoincrementales y `created_at`/`updated_at` en
`gestiones` igual que una sincronización SP normal; no es una copia física
idéntica de IDs ni marcas temporales previas (ningún módulo externo mantiene
claves foráneas contra esos campos).

Los payloads vencen según `SP_SYNC_SNAPSHOT_RETENTION_DAYS` (30 por defecto).
`sp-sync:snapshots-prune` elimina solo las filas personales vencidas y marca el
snapshot como `pruned`; no elimina sus metadatos de auditoría.

Restauración controlada:

```shell
php artisan sp-sync:snapshot-restore UUID \
  --reference=INC-2026-XXXX-ROLLBACK \
  --confirm=RESTAURAR-PERIODO
```

Las tablas de staging y snapshots contienen información personal y deben ser
accesibles únicamente por el usuario de base de datos de la aplicación y los
administradores autorizados. Los logs solo registran identificadores, conteos,
códigos y clases de error.

## Automatización y correo

Las frecuencias existentes no cambian: ambas fuentes se sincronizan cada hora
excepto a las 19:00; de lunes a sábado a las 19:00 se ejecutan llamadas,
gestiones y luego el correo. Si una fuente falla, no se envía. La tabla
`sp_sync_report_deliveries` reserva una fecha de reporte y evita duplicados. Una
reserva abandonada puede reclamarse tras
`SP_SYNC_REPORT_CLAIM_TIMEOUT_MINUTES`.

## Recuperación 26/11/2026–02/12/2026

Ejecutar un día a la vez, sin `--send-mail`, después de validar un dry-run y el
estado local. Para gestiones, `--to` es inclusivo:

```shell
php artisan gestiones:sync-sp-hourly --from=2026-11-26 --to=2026-11-26 --mode=operational
```

Para llamadas, `--to` es exclusivo:

```shell
php artisan llamadas:sync-sp-hourly \
  --from="2026-11-26 00:00:00" \
  --to="2026-11-27 00:00:00" \
  --mode=operational
```

Repetir cambiando el día hasta el intervalo 02/12–03/12. El 29/11, si ambos
lados están vacíos, quedará como `completed_no_changes` sin borrar nada.

## Estados relevantes

- `extracting`: lectura y staging en curso;
- `validating`: extracción terminada;
- `validated` / `validated_unverified`: dry-run concluido;
- `completed`: promoción confirmada;
- `completed_no_changes`: comparación idéntica o ambos lados vacíos;
- `completed_cleanup_pending`: promoción confirmada y staging por limpiar;
- `failed`: no se promovió el destino.

Los bloqueos internos son diarios y se mantienen además de
`withoutOverlapping()`, por lo que dos rangos solapados no pueden promoverse al
mismo tiempo.
