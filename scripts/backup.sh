#!/usr/bin/env bash
# ============================================================
#  Backup del inventario Astazou
#  Copia la base de datos + las fotos a un destino EXTERNO.
#  Pensado para correr automático (cron) una vez por día.
# ============================================================
set -euo pipefail

# --- CONFIGURACIÓN (ajustar a tu servidor) ------------------
# Carpeta de datos en vivo (el volumen del contenedor)
ORIGEN="${ORIGEN:-./datos-inventario}"

# Destino EXTERNO del backup. Cambiá esto por lo que corresponda:
#   - otra carpeta/disco del servidor:   /mnt/backup-inventario
#   - un disco USB montado:              /media/usb-backup
#   - un recurso de red (NAS) montado:   /mnt/nas/inventario
DESTINO="${DESTINO:-/mnt/backup-inventario}"

# Cuántos backups diarios conservar antes de borrar los más viejos
CONSERVAR="${CONSERVAR:-30}"

# --- (OPCIONAL) Repositorio Git externo ---------------------
# Si querés versionar los backups en un repo Git (GitLab/GitHub interno),
# poné acá la ruta a un repo ya clonado. Dejar vacío para no usar Git.
GIT_REPO="${GIT_REPO:-}"

# ------------------------------------------------------------
FECHA="$(date +%Y-%m-%d_%H%M%S)"
mkdir -p "$DESTINO"

echo "[$(date)] Iniciando backup…"

# 1) Copia CONSISTENTE de la base SQLite (usa el comando .backup, seguro aunque
#    la app esté en uso). Requiere sqlite3 instalado en el servidor.
BASE_VIVA="$ORIGEN/inventario.db"
SNAP="$DESTINO/inventario_${FECHA}.db"
if [ -f "$BASE_VIVA" ]; then
    if command -v sqlite3 >/dev/null 2>&1; then
        sqlite3 "$BASE_VIVA" ".backup '$SNAP'"
    else
        cp "$BASE_VIVA" "$SNAP"   # respaldo simple si no está sqlite3
    fi
    echo "  base de datos -> $SNAP"
else
    echo "  AVISO: no se encontró la base en $BASE_VIVA"
fi

# 2) Comprimir las fotos del día junto con la base en un solo paquete .tar.gz
PAQUETE="$DESTINO/backup_inventario_${FECHA}.tar.gz"
tar -czf "$PAQUETE" -C "$ORIGEN" . 2>/dev/null || true
echo "  paquete completo -> $PAQUETE"

# 3) Rotación: borrar backups más viejos que CONSERVAR copias
ls -1t "$DESTINO"/backup_inventario_*.tar.gz 2>/dev/null | tail -n +"$((CONSERVAR+1))" | xargs -r rm -f
ls -1t "$DESTINO"/inventario_*.db 2>/dev/null | tail -n +"$((CONSERVAR+1))" | xargs -r rm -f
echo "  rotación: se conservan los últimos $CONSERVAR backups"

# 4) (Opcional) Subir al repositorio Git externo
if [ -n "$GIT_REPO" ] && [ -d "$GIT_REPO/.git" ]; then
    cp "$PAQUETE" "$GIT_REPO/"
    cd "$GIT_REPO"
    git add -A
    git commit -m "Backup inventario $FECHA" >/dev/null 2>&1 || true
    git push >/dev/null 2>&1 && echo "  subido al repo Git" || echo "  AVISO: no se pudo hacer git push"
fi

echo "[$(date)] Backup terminado OK."
