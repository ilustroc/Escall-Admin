# AI Handoff — Sincronización SP (Revisión `fix/sp-sync-operational`)

## Objetivo actual

Rama `fix/sp-sync-operational` actualizada tras resolver las tres observaciones de revisión sobre el commit `c345368`.

## Cambios aplicados en este ajuste

1. **`UploadRptGestionesDailyRclone.php` + `SpSyncFreshnessGuard.php`:** Validación mensual completa `$fi..$ff` (`allowPreAuditHistory: true`), contemplando días anteriores al inicio de auditoría SP (`SP_SYNC_AUDIT_STARTED_AT` o primer `range_start` real) con advertencia explícita sin asumir completitud ante ausencia de auditoría; los huecos o fallos post-despliegue bloquean la distribución.
2. **Exclusión de `dry-run` en `SpSyncFreshnessGuard.php`:** Columna `dry_run` en `sp_sync_runs` (registrada desde `SpSyncPipeline` / `SpSyncRunStore`) y filtro `dry_run = false` + exclusión de `validated`/`validated_unverified` para que diagnósticos posteriores no bloqueen reportes.
3. **`SpSyncSnapshotService.php` + `docs/SP_SYNC_SAFETY.md`:** Verificado que ningún módulo externo depende de `id` ni `created_at`/`updated_at` de `gestiones`/`llamadas`; documentado que `restore()` recupera el contenido operativo regenerando IDs autoincrementales y timestamps igual que la sincronización normal.

## Últimas pruebas ejecutadas

- `php -d memory_limit=128M vendor/bin/phpunit tests/Feature/SpSyncDistributionGuardTest.php tests/Feature/SpSyncOperationalTest.php tests/Feature/ReporteKpInvestAuditTest.php` → **27 tests, 109 assertions** (`00:04.481`, **20.00 MB**).
- `php vendor/bin/pint --test` en los archivos modificados → **passed**.
- `git diff --check` → **exit 0**.

## Siguiente acción concreta

Revisar el nuevo commit en `fix/sp-sync-operational`, confirmar cuota cPanel y autorizar merge a `main` / despliegue.
