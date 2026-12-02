#!/usr/bin/env bash
set -euo pipefail

# Recuperacion historica reanudable de llamadas y gestiones SP (modo operational).
# Uso:
#   bash scripts/recover_sp_sync_history.sh [--start-date=YYYY-MM-DD] [--end-date=YYYY-MM-DD] [--dry-run] [--log-file=RUTA]

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT_DIR"

START_DATE="2026-11-26"
END_DATE="2026-12-02"
DRY_RUN=0
LOG_FILE=""
PHP_BIN="${PHP_BIN:-php}"

usage() {
  cat <<'EOF'
Uso: bash scripts/recover_sp_sync_history.sh [opciones]
  --start-date=YYYY-MM-DD   Fecha inicial inclusiva (por defecto: 2026-11-26)
  --end-date=YYYY-MM-DD     Fecha final inclusiva (por defecto: 2026-12-02)
  --dry-run                 Ejecuta validacion sin modificar registros locales
  --log-file=RUTA           Archivo de registro (por defecto en storage/logs/)
  -h, --help                Muestra esta ayuda
EOF
}

validate_date() {
  local value="$1"
  local label="$2"

  if [[ ! "$value" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]]; then
    echo "Error: ${label} debe tener formato YYYY-MM-DD (recibido: '${value}')." >&2
    exit 2
  fi

  local parsed
  if ! parsed="$(date -d "$value" +"%Y-%m-%d" 2>/dev/null)" || [[ "$parsed" != "$value" ]]; then
    echo "Error: ${label} no es una fecha valida del calendario (recibido: '${value}')." >&2
    exit 2
  fi
}

for arg in "$@"; do
  case "$arg" in
    --start-date=*) START_DATE="${arg#*=}" ;;
    --end-date=*) END_DATE="${arg#*=}" ;;
    --dry-run) DRY_RUN=1 ;;
    --log-file=*) LOG_FILE="${arg#*=}" ;;
    -h|--help) usage; exit 0 ;;
    *)
      echo "Error: opcion no reconocida: ${arg}" >&2
      usage >&2
      exit 2
      ;;
  esac
done

validate_date "$START_DATE" "--start-date"
validate_date "$END_DATE" "--end-date"

if [[ "$START_DATE" > "$END_DATE" ]]; then
  echo "Error: --start-date (${START_DATE}) no puede ser posterior a --end-date (${END_DATE})." >&2
  exit 2
fi

if [[ -z "$LOG_FILE" ]]; then
  mkdir -p "${ROOT_DIR}/storage/logs"
  LOG_FILE="${ROOT_DIR}/storage/logs/sp-sync-recovery-$(date +%Y%m%d_%H%M%S).log"
else
  mkdir -p "$(dirname "$LOG_FILE")"
fi

log() {
  local line="[$(date '+%Y-%m-%d %H:%M:%S')] $*"
  printf '%s\n' "$line" | tee -a "$LOG_FILE"
}

DRY_FLAG=()
if [[ "$DRY_RUN" -eq 1 ]]; then
  DRY_FLAG=(--dry-run)
fi

STOP_AFTER="$(date -d "${END_DATE} + 1 day" +"%Y-%m-%d")"
CURRENT="$START_DATE"

log "Inicio recuperacion SP: start=${START_DATE}, end=${END_DATE}, dry_run=${DRY_RUN}, log=${LOG_FILE}"

while [[ "$CURRENT" != "$STOP_AFTER" ]]; do
  NEXT="$(date -d "${CURRENT} + 1 day" +"%Y-%m-%d")"

  log "[$CURRENT] Ejecutando llamadas:sync-sp-hourly (${CURRENT} 00:00:00 -> ${NEXT} 00:00:00)"
  if ! "$PHP_BIN" artisan llamadas:sync-sp-hourly \
    --from="${CURRENT} 00:00:00" \
    --to="${NEXT} 00:00:00" \
    --mode=operational \
    "${DRY_FLAG[@]}" 2>&1 | tee -a "$LOG_FILE"; then
    log "ERROR: fallo llamadas:sync-sp-hourly en ${CURRENT}. Reanudar con --start-date=${CURRENT} --end-date=${END_DATE}"
    exit 1
  fi

  log "[$CURRENT] Ejecutando gestiones:sync-sp-hourly (${CURRENT} -> ${CURRENT})"
  if ! "$PHP_BIN" artisan gestiones:sync-sp-hourly \
    --from="$CURRENT" \
    --to="$CURRENT" \
    --mode=operational \
    "${DRY_FLAG[@]}" 2>&1 | tee -a "$LOG_FILE"; then
    log "ERROR: fallo gestiones:sync-sp-hourly en ${CURRENT}. Reanudar con --start-date=${CURRENT} --end-date=${END_DATE}"
    exit 1
  fi

  log "[$CURRENT] Dia completado correctamente."
  CURRENT="$NEXT"
done

log "Recuperacion SP finalizada sin errores (${START_DATE} .. ${END_DATE})."
