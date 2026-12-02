# AI Handoff — Sincronización SP (Cierre Técnico)

## Objetivo actual

Cierre técnico de la incidencia SP en `Escall-Admin`, listo para revisión final, commit y despliegue.

## Estado real de la implementación

- **Modo `operational`, staging, snapshots, rollback y guardias:** Implementados y verificados.
- **Migración InnoDB reanudable (`2026_12_02_000001_add_operational_sp_sync_safety.php`):** Preflight previo a cualquier DDL (motores, índices, compatibilidad FK y filas huérfanas), conversión segura sin `DB::transaction`, verificación idempotente `Schema::hasColumn` / `Schema::hasTable` y engine `InnoDB` explícito en las 6 tablas `sp_sync_*`. Probado en MariaDB `10.6.28` simulando fallo parcial DDL (`RESUME_OK=1`).
- **Memoria en lotes:** `SpSyncRunStore::withoutQueryRecording()` suspende `QueryLog` e Ignition `QueryRecorder` durante `execute()` y `restore()`, y `tableChecksum()` pagina por keyset `(row_checksum, id)` en lotes de `2000`.
- **Recuperación histórica:** `llamadas:sync-sp-hourly` divide en slices diarios (`--to` exclusivo) y `gestiones:sync-sp-hourly` acepta `--from`/`--to` inclusivo por día; ambos admiten reanudación desde cualquier fecha (días ya sincronizados quedan `completed_no_changes`).

## Archivos modificados en el cierre

- `database/migrations/2026_12_02_000001_add_operational_sp_sync_safety.php`
- `docs/AI_HANDOFF.md`

*(Total workspace vs `HEAD`: 151 entradas en `git status --short`; `git diff --stat HEAD`: 76 files changed, 1459 insertions(+), 812 deletions(-), incluyendo compilación `public/build/`.)*

## Últimas pruebas ejecutadas

- **Suite completa PHPUnit (`memory_limit=128M`, SQLite):** `php -d memory_limit=128M vendor/bin/phpunit` → **252 tests, 1458 assertions, 12 skipped** (11 `SpSyncMariaDbTest` + 1 skip estándar), `00:53.167`, **36.00 MB**.
- **Suite MariaDB `10.6.28` (`memory_limit=128M`):** `php -d memory_limit=128M vendor/bin/phpunit -c phpunit.mariadb.xml` → **11/11 aprobadas** (67 assertions, `01:24.604`, pico **24.00 MB**; 50k aislada: **22.00 MB**).
- **Reanudación parcial DDL (`10.6.28`):** `RESUME_OK=1`.
- **`git diff --check`:** `0` errores.
- **`php vendor/bin/pint --test`:** `exit 1` por 30 archivos (25 previos sin modificar o ajenos al módulo + `SendKpInvestWeeklyMail.php`, `UploadRptGestionesDailyRclone.php`, `SpSyncRunStore.php`, `SpSyncSnapshotService.php`, `2026_12_02_000001_add_operational_sp_sync_safety.php` con reglas menores de estilo).

## Estimación de almacenamiento de snapshots (retención 7 días)

- Medición observada en prueba `50k` `llamadas` (`sp-sync-mariadb-metrics.json`): `50,000` filas en `sp_sync_snapshot_rows` = **`55,246,848` bytes (~`52.69 MB`, ~`1,105 bytes/fila`)** vs `64,126,976` bytes en `llamadas` (`0.86x`).
- Proyección exacta de 7 días en producción: **pendiente** de confirmar volumen diario de `gestiones`/`llamadas`, frecuencia de cambios horarios (`completed_no_changes` no crea snapshot) y cuota cPanel. Referencia orientativa: cada snapshot cuesta ~`0.86x` del periodo respaldado; en `llamadas` prod (`234,768` filas / `99.44 MB` ≈ `444 bytes/fila`), 1 día típico de pocos miles de filas ronda unos pocos MB por snapshot.

## Error pendiente

- Ninguno funcional en el módulo SP (`pint --test` solo reporta formato).

## Siguiente acción concreta

1. Revisar `git diff`, confirmar cuota cPanel y autorizar commit/push/despliegue.
2. En producción (PHP 8.2.36 `512M`): configurar `SP_SYNC_MODE=operational`, `SP_SYNC_OPERATIONAL_ENABLED=true`, `SP_SYNC_SNAPSHOT_RETENTION_DAYS=7`, ejecutar `php artisan migrate --force` y correr recuperación histórica día a día desde `2026-11-26`.
