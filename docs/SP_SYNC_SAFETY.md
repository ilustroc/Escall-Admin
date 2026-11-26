# Contrato de seguridad para sincronizaciones SP

## Regla de promoción

Una ejecución que modifica `gestiones` o `llamadas` requiere un manifiesto
autoritativo independiente de la extracción. El manifiesto contiene:

- total esperado de filas;
- referencia auditable de su origen;
- opcionalmente un checksum SHA-256.

Sin manifiesto solamente se permite `--dry-run`. Una ejecución normal se detiene
con `source_manifest_missing` y no abre la transacción de reemplazo.

Los procedimientos `sp_gestiones` y `ESCALL.sp_gestiones_nc` no exponen en el
código actual un total o checksum autoritativo. Antes de habilitar las tareas
programadas debe acordarse con el propietario del origen uno de estos contratos:

1. un segundo result set con total y checksum calculados sobre el mismo snapshot;
2. un procedimiento de manifiesto que comparta snapshot/versión con la extracción;
3. un manifiesto firmado y persistido por el sistema fuente.

Un conteo obtenido repitiendo la misma consulta no garantiza snapshot ni
completitud y no debe tratarse como autoritativo.

## Checksum `sp-sync-sha256-v1`

Cada fila mapeada se serializa como JSON UTF-8 con claves ordenadas y se calcula
su SHA-256. Los hashes de fila se ordenan lexicográficamente y el checksum final
es el SHA-256 de cada hash seguido de `\n`. El algoritmo es independiente del
orden de llegada y conserva la multiplicidad de filas repetidas.

## Respuesta vacía

Solo se promueve un vacío cuando concurren las tres condiciones:

- manifiesto autoritativo con total cero;
- `--allow-empty`;
- `--confirm-empty=ELIMINAR-SIN-ORIGEN`.

La pantalla web no ofrece esta operación. Debe ejecutarse de forma controlada
por CLI y queda registrada en `sp_sync_runs`.

## Estados

- `extracting`: lectura y staging en curso;
- `validating`: extracción terminada;
- `validated` / `validated_unverified`: `dry-run` concluido;
- `completed`: promoción y auditoría confirmadas en la misma transacción;
- `completed_cleanup_pending`: promoción confirmada, staging pendiente de limpiar;
- `failed`: el destino no fue promovido.

`sp_sync_runs` no almacena datos personales. `sp_sync_staging` sí contiene el
payload temporal necesario para promover y debe restringirse al usuario de la
aplicación. El pipeline elimina el staging al finalizar; un proceso de limpieza
de ejecuciones huérfanas deberá añadirse cuando se implemente el monitoreo de
automatizaciones.
