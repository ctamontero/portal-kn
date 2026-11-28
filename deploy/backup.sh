#!/usr/bin/env bash
# Portal KN 2.0 — respaldo diario de la base portal_kn (14 días). Lo ejecuta /etc/cron.d/portal-kn.
set -euo pipefail
DIR=/var/backups/portal-kn/daily
DUMP="$(command -v mariadb-dump || command -v mysqldump)"
mkdir -p "$DIR"; chmod 700 /var/backups/portal-kn "$DIR"
FILE="$DIR/portal_kn-$(date +%Y%m%d-%H%M).sql.gz"
"$DUMP" -uroot --protocol=socket --single-transaction --routines --triggers --events portal_kn 2>>"$DIR/errors.log" | gzip > "$FILE"
chmod 600 "$FILE"
# Evidencias de órdenes (fotos y PDF), copia incremental del día
EVID=/var/www/portal-kn/storage/app/private/work-orders
if [[ -d $EVID ]]; then
  tar -czf "$DIR/evidencias-$(date +%Y%m%d).tar.gz" -C "$(dirname "$EVID")" "$(basename "$EVID")" 2>>"$DIR/errors.log" && chmod 600 "$DIR/evidencias-$(date +%Y%m%d).tar.gz"
fi
# 2.6 · Archivos de reportes de incidentes (fotos, videos y documentos)
INC=/var/www/portal-kn/storage/app/private/incidents
if [[ -d $INC ]]; then
  tar -czf "$DIR/incidentes-$(date +%Y%m%d).tar.gz" -C "$(dirname "$INC")" "$(basename "$INC")" 2>>"$DIR/errors.log" && chmod 600 "$DIR/incidentes-$(date +%Y%m%d).tar.gz"
fi
# 2.7–2.9 · Fotos de asistencia y archivos de flotilla (recibos, facturas, documentos, inspecciones)
for SUB in attendance fleet; do
  D=/var/www/portal-kn/storage/app/private/$SUB
  if [[ -d $D ]]; then
    tar -czf "$DIR/$SUB-$(date +%Y%m%d).tar.gz" -C "$(dirname "$D")" "$SUB" 2>>"$DIR/errors.log" && chmod 600 "$DIR/$SUB-$(date +%Y%m%d).tar.gz"
  fi
done
# .env (claves) junto al respaldo: sin él no se pueden descifrar las sesiones ni firmar con el SICF
install -m 600 /var/www/portal-kn/.env "$DIR/env-$(date +%Y%m%d)"
find "$DIR" -type f \( -name 'portal_kn-*.sql.gz' -o -name 'env-*' -o -name 'evidencias-*.tar.gz' -o -name 'incidentes-*.tar.gz' -o -name 'attendance-*.tar.gz' -o -name 'fleet-*.tar.gz' \) -mtime +14 -delete
echo "$(date '+%F %T') ok $(du -h "$FILE" | cut -f1) $FILE"
