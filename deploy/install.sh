#!/usr/bin/env bash
# =============================================================================
#  Portal KN 2.0 · Fase 1 — instalador para SICF-STG (192.168.25.247)
#
#  Instala el Portal KN en /var/www/portal-kn, servido en http://<IP>/portal,
#  con base de datos propia (portal_kn) y su propio pool PHP-FPM, junto al
#  SICF-RD sin modificarlo. Lo único que toca del SICF es UNA línea "include"
#  en su sitio de Nginx (con respaldo, validación y reversión automática).
#
#  Uso (como root, desde la carpeta descomprimida del paquete):
#     sudo bash deploy/install.sh --check                 # diagnóstico, no cambia nada
#     sudo bash deploy/install.sh --install [--legacy-dump /ruta/soluc751_portal_sql.gz]
#     sudo bash deploy/install.sh --update                # nueva versión del código
#     sudo bash deploy/install.sh --import-legacy /ruta/dump.sql.gz
#     sudo bash deploy/install.sh --uninstall             # quita Nginx/pool/cron; conserva BD y archivos
#  Opciones: --skip-tests  (no recomendado)   --clean-old  (retira restos del intento anterior "portalkn")
# =============================================================================
set -Eeuo pipefail

APP_NAME="portal-kn"
APP_DIR="/var/www/portal-kn"
APP_USER="portalkn"
URL_PATH="/portal"
SERVER_IP="${PORTALKN_IP:-192.168.25.247}"
DB_NAME="portal_kn"
DB_TEST="portal_kn_testing"
DB_LEGACY="portalkn_legacy"
DB_USER="portal_kn"
SICF_DIR="/var/www/sicf-rd"
SICF_ROOT="${SICF_DIR}/public"
SNIPPET="/etc/nginx/snippets/${APP_NAME}.conf"
MARKER="# PORTAL-KN (no editar: deploy/install.sh)"
CRON_FILE="/etc/cron.d/${APP_NAME}"
BACKUP_DIR="/var/backups/${APP_NAME}"
LOG_FILE="/var/log/${APP_NAME}-install.log"
LARAVEL_CONSTRAINT="laravel/laravel:^13.0"

PKG_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC_DIR="${PKG_DIR}/src"
STAMP="$(date +%Y%m%d-%H%M%S)"

MODE="" ; LEGACY_DUMP="" ; SKIP_TESTS=0 ; CLEAN_OLD=0
while [[ $# -gt 0 ]]; do
  case "$1" in
    --check) MODE=check ;;
    --install) MODE=install ;;
    --update) MODE=update ;;
    --uninstall) MODE=uninstall ;;
    --import-legacy) MODE=import; LEGACY_DUMP="${2:-}"; shift ;;
    --legacy-dump) LEGACY_DUMP="${2:-}"; shift ;;
    --skip-tests) SKIP_TESTS=1 ;;
    --clean-old) CLEAN_OLD=1 ;;
    -h|--help) sed -n '2,20p' "$0"; exit 0 ;;
    *) echo "Opción desconocida: $1"; exit 2 ;;
  esac
  shift
done
[[ -z "$MODE" ]] && MODE=check

# ----------------------------------------------------------------- utilidades
if [[ -t 1 ]]; then B=$'\e[1m'; G=$'\e[32m'; Y=$'\e[33m'; R=$'\e[31m'; N=$'\e[0m'; else B=""; G=""; Y=""; R=""; N=""; fi
ok()   { echo "  ${G}✔${N} $*"; }
warn() { echo "  ${Y}!${N} $*"; WARNINGS=$((WARNINGS+1)); }
bad()  { echo "  ${R}✘${N} $*"; ERRORS=$((ERRORS+1)); }
step() { echo; echo "${B}== $* ==${N}"; }
die()  { echo "${R}ERROR:${N} $*" >&2; exit 1; }
WARNINGS=0; ERRORS=0
NGINX_TOUCHED=0; NGINX_BACKUPS=()

on_error() {
  local code=$?
  echo "${R}La instalación se detuvo (línea ${BASH_LINENO[0]}, código ${code}).${N}" >&2
  if [[ $NGINX_TOUCHED -eq 1 ]]; then
    echo "Revirtiendo el cambio en Nginx para proteger el SICF..." >&2
    restore_nginx || true
  fi
  echo "Registro completo: ${LOG_FILE}" >&2
}
trap on_error ERR

as_app() { sudo -u "$APP_USER" -H "$@"; }
artisan() { (cd "$APP_DIR" && as_app php artisan "$@"); }

sql_root() { "$DB_CLI" -uroot --protocol=socket -N -B -e "$1"; }

need_root() { [[ $EUID -eq 0 ]] || die "Ejecute con sudo."; }

env_get() { # env_get archivo CLAVE  (lee sin ejecutar el archivo)
  [[ -r "$1" ]] || return 0
  grep -E "^${2}=" "$1" | tail -n1 | cut -d= -f2- | sed -E 's/^"(.*)"$/\1/; s/^'"'"'(.*)'"'"'$/\1/' || true
}

http_code() { # http_code ruta
  curl -s -o /dev/null -m 10 -w '%{http_code}' -H "Host: ${SERVER_IP}" "http://127.0.0.1$1" 2>/dev/null || echo 000
}

# --------------------------------------------------------------- diagnóstico
detect() {
  PHP_BIN="$(command -v php || true)"
  PHP_VER="$([[ -n $PHP_BIN ]] && php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' || echo '')"
  FPM_SERVICE="php${PHP_VER}-fpm"
  FPM_POOL_DIR="/etc/php/${PHP_VER}/fpm/pool.d"
  FPM_BIN="$(command -v "php-fpm${PHP_VER}" || true)"
  POOL_FILE="${FPM_POOL_DIR}/${APP_NAME}.conf"
  FPM_SOCK="/run/php/${APP_NAME}.sock"
  DB_CLI="$(command -v mariadb || command -v mysql || true)"
  DUMP_CLI="$(command -v mariadb-dump || command -v mysqldump || true)"
  COMPOSER="$(command -v composer || true)"
  SICF_SITES=()
  while IFS= read -r f; do SICF_SITES+=("$f"); done < <(grep -lsE "root[[:space:]]+${SICF_ROOT}/?;" /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*.conf 2>/dev/null || true)
  SICF_DB_HOST="$(env_get "${SICF_DIR}/.env" DB_HOST)"; SICF_DB_HOST="${SICF_DB_HOST:-127.0.0.1}"
  SICF_DB_PORT="$(env_get "${SICF_DIR}/.env" DB_PORT)"; SICF_DB_PORT="${SICF_DB_PORT:-3306}"
  SICF_DB_NAME="$(env_get "${SICF_DIR}/.env" DB_DATABASE)"
  DB_ENGINE=""; DB_VERSION=""
  if [[ -n $DB_CLI ]] && DB_VERSION="$(sql_root 'SELECT VERSION()' 2>/dev/null)"; then
    [[ $DB_VERSION == *MariaDB* ]] && DB_ENGINE=mariadb || DB_ENGINE=mysql
  fi
}

check() {
  step "Diagnóstico (no se cambia nada)"
  [[ -f /etc/os-release ]] && ok "Sistema: $(. /etc/os-release; echo "$PRETTY_NAME")"
  command -v nginx >/dev/null && ok "Nginx: $(nginx -v 2>&1 | cut -d/ -f2)" || bad "Nginx no está instalado"
  [[ -n $PHP_VER ]] && ok "PHP ${PHP_VER}" || bad "PHP no encontrado"
  [[ -n $FPM_BIN ]] && systemctl is-active --quiet "$FPM_SERVICE" && ok "Servicio ${FPM_SERVICE} activo" || bad "Servicio ${FPM_SERVICE} no activo"
  local missing=()
  for ext in pdo_mysql mbstring xml dom ctype curl openssl tokenizer fileinfo filter session; do
    php -m 2>/dev/null | grep -qix "$ext" || missing+=("$ext")
  done
  [[ ${#missing[@]} -eq 0 ]] && ok "Extensiones PHP requeridas presentes" || bad "Faltan extensiones PHP: ${missing[*]}  →  sudo apt install $(printf "php${PHP_VER}-%s " "${missing[@]}" | sed 's/php[0-9.]*-pdo_mysql/php'"$PHP_VER"'-mysql/')"
  php -m 2>/dev/null | grep -qix zip && ok "PHP con zip (archivos KMZ del Mapa FTTH)" || warn "PHP sin zip: el Mapa FTTH acepta KML pero no KMZ  →  sudo apt install php${PHP_VER}-zip"
  php -r 'exit(defined("PASSWORD_ARGON2ID")?0:1);' 2>/dev/null && ok "PHP con Argon2id (contraseñas del portal anterior)" || warn "PHP sin Argon2id: los usuarios migrados no podrán entrar con su clave anterior (habrá que restablecerla)"
  [[ -n $COMPOSER ]] && ok "Composer: $(composer --version 2>/dev/null | head -n1 | awk '{print $3}')" || bad "Composer no instalado (lo usa también el SICF; instale con: sudo apt install composer)"
  command -v rsync >/dev/null && ok "rsync" || bad "Falta rsync  →  sudo apt install rsync"
  command -v curl >/dev/null && ok "curl" || bad "Falta curl"
  [[ -n $DB_ENGINE ]] && ok "Base de datos: ${DB_VERSION} (driver Laravel: ${DB_ENGINE}), acceso root por socket" || bad "No se pudo entrar a la BD como root por socket (pruebe: sudo mariadb -e 'select 1')"
  [[ -n $DUMP_CLI ]] && ok "Respaldo con $(basename "$DUMP_CLI")" || warn "No hay mariadb-dump/mysqldump"

  # SICF
  [[ -d $SICF_DIR ]] && ok "SICF-RD encontrado en ${SICF_DIR}" || warn "No se encontró ${SICF_DIR}"
  if [[ ${#SICF_SITES[@]} -gt 0 ]]; then ok "Sitio Nginx del SICF: ${SICF_SITES[*]}"; else bad "No se encontró el sitio Nginx con root ${SICF_ROOT}"; fi
  [[ -n $SICF_DB_NAME ]] && ok "BD del SICF: ${SICF_DB_NAME} en ${SICF_DB_HOST}:${SICF_DB_PORT} (solo se lee para usar el mismo host/puerto)"
  for d in "$DB_NAME" "$DB_TEST" "$DB_LEGACY"; do
    [[ "$d" == "$SICF_DB_NAME" ]] && bad "Conflicto: la BD del SICF se llama ${d}"
  done
  local code; code="$(http_code /)"; ok "El SICF responde HTTP ${code} en http://${SERVER_IP}/ (se volverá a comprobar al final)"

  # /portal y restos del intento anterior
  if grep -qsF "$MARKER" "${SICF_SITES[@]:-/dev/null}"; then
    ok "La línea include del Portal KN ya está en el sitio del SICF (reinstalación)"
  elif grep -qsE "location[^{]*${URL_PATH}" /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*.conf 2>/dev/null; then
    bad "Ya existe una location ${URL_PATH} en Nginx (¿intento anterior?). Use --clean-old o retírela."
    grep -nsE "location[^{]*${URL_PATH}|PORTALKN|portalkn" /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*.conf 2>/dev/null | sed 's/^/      /' || true
  else
    ok "La ruta ${URL_PATH} está libre"
  fi
  local old=()
  grep -qsE "PORTALKN|snippets/portalkn\.conf" /etc/nginx/sites-enabled/* 2>/dev/null && old+=("include PORTALKN en Nginx")
  [[ -f /etc/nginx/snippets/portalkn.conf ]] && old+=("/etc/nginx/snippets/portalkn.conf")
  [[ -f /etc/nginx/sites-enabled/portalkn.local || -f /etc/nginx/sites-enabled/portalkn ]] && old+=("sitio portalkn en sites-enabled")
  ls "${FPM_POOL_DIR}"/portalkn*.conf >/dev/null 2>&1 && old+=("pool PHP-FPM portalkn")
  [[ -d /var/www/portalkn ]] && old+=("/var/www/portalkn")
  if [[ ${#old[@]} -gt 0 ]]; then warn "Restos del intento anterior: ${old[*]}  (--clean-old los respalda y retira)"; else ok "Sin restos del intento anterior"; fi

  # triggers de auditoría
  if [[ -n $DB_ENGINE ]]; then
    local lb trust; lb="$(sql_root 'SELECT @@log_bin' 2>/dev/null || echo 0)"; trust="$(sql_root 'SELECT @@log_bin_trust_function_creators' 2>/dev/null || echo 0)"
    if [[ $lb == 1 && $trust != 1 ]]; then ok "Binlog activo: los triggers de auditoría se crearán como root (no hace falta cambiar la configuración)"; else ok "Triggers de auditoría: sin restricciones"; fi
  fi
  if [[ -f $APP_DIR/artisan ]] && ! grep -qsF "$MARKER" /etc/nginx/sites-enabled/* 2>/dev/null; then warn "${APP_DIR} tiene una instalación sin publicar: --install la reanuda"
  elif [[ -f $APP_DIR/artisan ]]; then warn "${APP_DIR} ya instalado y publicado: use --update"
  elif [[ -d $APP_DIR ]]; then warn "${APP_DIR} existe sin Laravel"
  else ok "${APP_DIR} libre"; fi
  [[ -d $SRC_DIR ]] && ok "Paquete: ${SRC_DIR}" || bad "No se encuentra ${SRC_DIR} (ejecute desde la carpeta del paquete)"
  local free; free="$(df -Pm /var/www | awk 'NR==2{print $4}')"; [[ $free -gt 1024 ]] && ok "Espacio libre en /var/www: ${free} MB" || warn "Poco espacio libre en /var/www: ${free} MB"
  ping -c1 -W2 repo.packagist.org >/dev/null 2>&1 || curl -s -m 8 -o /dev/null https://repo.packagist.org/packages.json && ok "Acceso a Packagist" || bad "Sin acceso a repo.packagist.org (Composer lo necesita)"

  echo
  if [[ $ERRORS -gt 0 ]]; then echo "${R}${ERRORS} problema(s) bloqueante(s)${N}, ${WARNINGS} aviso(s)."; return 1; fi
  echo "${G}Listo para instalar${N} (${WARNINGS} aviso(s))."
}

# ------------------------------------------------------------------- nginx
backup_file() { mkdir -p "$BACKUP_DIR/$STAMP"; cp -a "$1" "$BACKUP_DIR/$STAMP/$(echo "$1" | tr / _)"; NGINX_BACKUPS+=("$1"); }
restore_nginx() {
  for f in "${NGINX_BACKUPS[@]}"; do cp -a "$BACKUP_DIR/$STAMP/$(echo "$f" | tr / _)" "$f"; done
  nginx -t >/dev/null 2>&1 && systemctl reload nginx && echo "Nginx restaurado al estado anterior." >&2
}

write_snippet() {
  cat > "$SNIPPET" <<EOF
# Portal KN 2.0 en ${URL_PATH}  — generado por ${APP_DIR}/deploy/install.sh (${STAMP})
# Se incluye dentro del server{} del SICF-RD; todo lo de ${URL_PATH}/ va al pool propio del portal.
location = ${URL_PATH} { return 301 ${URL_PATH}/; }

location ^~ ${URL_PATH}/ {
    alias ${APP_DIR}/public/;
    index index.php;
    client_max_body_size 450m;   # videos del KB (400 MB) e incidentes (100 MB) + margen
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Referrer-Policy "same-origin" always;

    location ~ /\\. { deny all; return 404; }

    location = ${URL_PATH}/index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME \$request_filename;
        fastcgi_param SCRIPT_NAME ${URL_PATH}/index.php;
        fastcgi_param DOCUMENT_ROOT ${APP_DIR}/public;
        fastcgi_param HTTP_PROXY "";
        fastcgi_pass unix:${FPM_SOCK};
        fastcgi_read_timeout 300s;
    }
    location ~ \\.php\$ { return 404; }

    try_files \$uri \$uri/ @portal_kn;
}

location @portal_kn {
    rewrite ^ ${URL_PATH}/index.php last;
}
EOF
}

attach_nginx() {
  step "Nginx: publicar ${URL_PATH} dentro del sitio del SICF"
  [[ ${#SICF_SITES[@]} -gt 0 ]] || die "No se encontró el sitio del SICF."
  local before; before="$(http_code /)"
  write_snippet; ok "Snippet ${SNIPPET}"
  for site in "${SICF_SITES[@]}"; do
    site="$(readlink -f "$site")"
    if grep -qF "$MARKER" "$site"; then ok "Include ya presente en ${site}"; continue; fi
    backup_file "$site"; NGINX_TOUCHED=1
    # Inserta la línea justo después de cada "root /var/www/sicf-rd/public;" (una por server{})
    awk -v inc="    include ${SNIPPET}; ${MARKER}" -v rx="root[[:space:]]+${SICF_ROOT}/?;" '
      { print } $0 ~ rx { print inc }' "$site" > "${site}.portalkn.tmp"
    cat "${site}.portalkn.tmp" > "$site"; rm -f "${site}.portalkn.tmp"
    ok "Include añadido en ${site} (respaldo en ${BACKUP_DIR}/${STAMP})"
  done
  if ! nginx -t >>"$LOG_FILE" 2>&1; then restore_nginx; die "nginx -t falló; se revirtió el cambio. Ver ${LOG_FILE}"; fi
  systemctl reload nginx; ok "Nginx recargado (recarga en caliente, sin cortar conexiones)"
  sleep 1
  local after; after="$(http_code /)"
  if [[ "$before" != "$after" ]]; then
    restore_nginx; die "El SICF respondía ${before} y ahora ${after}. Se revirtió Nginx; el SICF quedó como estaba."
  fi
  ok "SICF intacto: sigue respondiendo HTTP ${after}"
  NGINX_TOUCHED=0
}

detach_nginx() {
  for site in /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*.conf; do
    [[ -f $site ]] || continue
    site="$(readlink -f "$site")"
    grep -qF "$MARKER" "$site" || continue
    backup_file "$site"
    grep -vF "$MARKER" "$site" > "${site}.portalkn.tmp"; cat "${site}.portalkn.tmp" > "$site"; rm -f "${site}.portalkn.tmp"
    ok "Include retirado de ${site}"
  done
  rm -f "$SNIPPET"
  nginx -t >>"$LOG_FILE" 2>&1 || { restore_nginx; die "nginx -t falló al retirar; se restauró."; }
  systemctl reload nginx
}

clean_old() {
  step "Retirando restos del intento anterior (con respaldo)"
  mkdir -p "$BACKUP_DIR/$STAMP/old"
  for site in /etc/nginx/sites-enabled/*; do
    [[ -f $site ]] || continue
    local real; real="$(readlink -f "$site")"
    if grep -qsE "snippets/portalkn\.conf|# PORTALKN" "$real"; then
      backup_file "$real"
      grep -vE "snippets/portalkn\.conf|# PORTALKN" "$real" > "${real}.tmp"; cat "${real}.tmp" > "$real"; rm -f "${real}.tmp"
      ok "Línea PORTALKN retirada de ${real}"
    fi
  done
  for f in /etc/nginx/sites-enabled/portalkn /etc/nginx/sites-enabled/portalkn.local; do
    [[ -e $f ]] && { cp -aL "$f" "$BACKUP_DIR/$STAMP/old/" ; rm -f "$f"; ok "Retirado ${f}"; }
  done
  [[ -f /etc/nginx/snippets/portalkn.conf ]] && { mv /etc/nginx/snippets/portalkn.conf "$BACKUP_DIR/$STAMP/old/"; ok "Retirado snippet portalkn.conf"; }
  for p in "${FPM_POOL_DIR}"/portalkn*.conf; do [[ -f $p ]] && { mv "$p" "$BACKUP_DIR/$STAMP/old/"; ok "Retirado pool $(basename "$p")"; }; done
  [[ -d /var/www/portalkn ]] && { mv /var/www/portalkn "$BACKUP_DIR/$STAMP/old/www-portalkn"; ok "Movido /var/www/portalkn a ${BACKUP_DIR}/${STAMP}/old"; }
  nginx -t >>"$LOG_FILE" 2>&1 || { restore_nginx; die "nginx -t falló; se restauró."; }
  systemctl reload nginx
  "$FPM_BIN" -t >>"$LOG_FILE" 2>&1 && systemctl reload "$FPM_SERVICE"
}

# ------------------------------------------------------------------- php-fpm
write_pool() {
  step "PHP-FPM: pool propio ${APP_NAME} (el pool del SICF no se toca)"
  write_pool_file
  if ! "$FPM_BIN" -t >>"$LOG_FILE" 2>&1; then rm -f "$POOL_FILE"; die "php-fpm -t falló; se retiró el pool. Ver ${LOG_FILE}"; fi
  systemctl reload "$FPM_SERVICE"
  for _ in 1 2 3 4 5; do [[ -S $FPM_SOCK ]] && break; sleep 1; done
  [[ -S $FPM_SOCK ]] && ok "Pool activo en ${FPM_SOCK}" || die "El socket ${FPM_SOCK} no apareció"
}

write_pool_file() {
  cat > "$POOL_FILE" <<EOF
; Portal KN 2.0 — pool propio, aislado del SICF-RD
[${APP_NAME}]
user = ${APP_USER}
group = ${APP_USER}
listen = ${FPM_SOCK}
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 8
pm.process_idle_timeout = 30s
pm.max_requests = 500
chdir = ${APP_DIR}
php_admin_value[error_log] = ${APP_DIR}/storage/logs/php-fpm.log
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 420M
php_admin_value[post_max_size] = 450M
php_admin_value[max_file_uploads] = 80
php_admin_value[max_input_time] = 600
php_admin_value[session.save_path] = ${APP_DIR}/storage/framework/sessions
EOF
}

# Al actualizar: rehace el pool y el snippet con los límites de esta versión, con respaldo y
# vuelta atrás si algo falla. El SICF debe seguir respondiendo igual; si no, se revierte.
refresh_pool() {
  [[ -f $POOL_FILE ]] || { write_pool; return; }
  local bak="$BACKUP_DIR/$STAMP/pool.conf"; mkdir -p "$BACKUP_DIR/$STAMP"; cp -a "$POOL_FILE" "$bak"
  write_pool_file
  if ! "$FPM_BIN" -t >>"$LOG_FILE" 2>&1; then cp -a "$bak" "$POOL_FILE"; warn "php-fpm -t falló; se dejó el pool anterior"; return; fi
  systemctl reload "$FPM_SERVICE"; ok "Pool ${APP_NAME} actualizado (subidas hasta 400 MB: videos del KB)"
}

refresh_snippet() {
  [[ -f $SNIPPET ]] || return 0
  local before; before="$(http_code /)"
  local bak="$BACKUP_DIR/$STAMP/snippet.conf"; mkdir -p "$BACKUP_DIR/$STAMP"; cp -a "$SNIPPET" "$bak"
  write_snippet
  if ! nginx -t >>"$LOG_FILE" 2>&1; then cp -a "$bak" "$SNIPPET"; warn "nginx -t falló; se dejó el snippet anterior"; return; fi
  systemctl reload nginx; sleep 1
  local after; after="$(http_code /)"
  if [[ "$before" != "$after" ]]; then
    cp -a "$bak" "$SNIPPET"; nginx -t >>"$LOG_FILE" 2>&1 && systemctl reload nginx
    warn "El SICF respondía ${before} y luego ${after}; se restauró el snippet anterior"; return
  fi
  ok "Nginx ${URL_PATH}: subidas hasta 120 MB; SICF intacto (HTTP ${after})"
}

# ------------------------------------------------------------------ base de datos
setup_database() {
  step "Base de datos propia (${DB_ENGINE}); la del SICF no se toca"
  local pass; pass="$(env_get "$APP_DIR/.env" DB_PASSWORD)"
  [[ -n $pass ]] || pass="$(openssl rand -hex 24)"
  DB_PASS="$pass"
  for d in "$DB_NAME" "$DB_TEST" "$DB_LEGACY"; do
    sql_root "CREATE DATABASE IF NOT EXISTS \`$d\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  done
  for h in localhost 127.0.0.1; do
    sql_root "CREATE USER IF NOT EXISTS '${DB_USER}'@'${h}' IDENTIFIED BY '${pass}'"
    sql_root "ALTER USER '${DB_USER}'@'${h}' IDENTIFIED BY '${pass}'"
    sql_root "GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'${h}'"
    sql_root "GRANT ALL PRIVILEGES ON \`${DB_TEST}\`.* TO '${DB_USER}'@'${h}'"
    sql_root "GRANT SELECT ON \`${DB_LEGACY}\`.* TO '${DB_USER}'@'${h}'"
  done
  sql_root "FLUSH PRIVILEGES"
  ok "Bases ${DB_NAME}, ${DB_TEST} (pruebas) y ${DB_LEGACY} (copia del portal viejo, solo lectura)"
  ok "Usuario ${DB_USER} con permisos únicamente sobre esas tres bases"
}

ensure_triggers() {
  local n; n="$(sql_root "SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA='${DB_NAME}' AND EVENT_OBJECT_TABLE='audit_logs'")"
  if [[ $n -lt 2 ]]; then
    "$DB_CLI" -uroot --protocol=socket "$DB_NAME" <<'SQL'
DROP TRIGGER IF EXISTS audit_logs_no_update;
DROP TRIGGER IF EXISTS audit_logs_no_delete;
CREATE TRIGGER audit_logs_no_update BEFORE UPDATE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs es de solo inserción';
CREATE TRIGGER audit_logs_no_delete BEFORE DELETE ON audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'audit_logs es de solo inserción';
SQL
    ok "Triggers de auditoría creados como root"
  else
    ok "Triggers de auditoría presentes"
  fi
}

import_legacy_dump() {
  local f="$1"
  [[ -r $f ]] || die "No se puede leer ${f}"
  step "Importando copia del portal viejo en ${DB_LEGACY}"
  local tables; tables="$(sql_root "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB_LEGACY}'")"
  if [[ $tables -gt 0 ]]; then
    warn "${DB_LEGACY} ya tiene ${tables} tablas; se reemplaza por la copia nueva"
    sql_root "DROP DATABASE \`${DB_LEGACY}\`"
    sql_root "CREATE DATABASE \`${DB_LEGACY}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
    for h in localhost 127.0.0.1; do sql_root "GRANT SELECT ON \`${DB_LEGACY}\`.* TO '${DB_USER}'@'${h}'"; done
  fi
  # Se quitan USE/CREATE DATABASE/DEFINER para que nada salga de la base destino.
  { if [[ $f == *.gz ]]; then zcat "$f"; else cat "$f"; fi; } \
    | sed -E '/^(USE |CREATE DATABASE)/Id; s#/\*!500[0-9]{2} DEFINER=[^*]*\*/##g; s/DEFINER=`[^`]+`@`[^`]+`//g' \
    | "$DB_CLI" -uroot --protocol=socket "$DB_LEGACY" 2>>"$LOG_FILE"
  ok "Copia importada: $(sql_root "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB_LEGACY}'") tablas, $(sql_root "SELECT COUNT(*) FROM \`${DB_LEGACY}\`.users") usuarios"
  artisan portalkn:import-legacy-users
  artisan portalkn:import-legacy-employees
}

# ------------------------------------------------------------------- código
write_env() {
  local envf="$APP_DIR/.env"
  local inbound; inbound="$(env_get "$envf" PORTALKN_INBOUND_SECRET_SICF)"; [[ -n $inbound ]] || inbound="$(openssl rand -hex 32)"
  local outbound; outbound="$(env_get "$envf" SICF_API_SECRET)"; [[ -n $outbound ]] || outbound="$(openssl rand -hex 32)"
  local key; key="$(env_get "$envf" APP_KEY)"
  local tmp; tmp="$(mktemp)"
  cat > "$tmp" <<EOF
APP_NAME="Portal KN"
APP_ENV=production
APP_KEY=${key}
APP_DEBUG=false
APP_URL=http://${SERVER_IP}${URL_PATH}
APP_LOCALE=es
APP_FALLBACK_LOCALE=es
APP_FAKER_LOCALE=es_ES
APP_TIMEZONE=America/Santo_Domingo

LOG_CHANNEL=daily
LOG_LEVEL=warning
LOG_DAILY_DAYS=30

DB_CONNECTION=${DB_ENGINE}
DB_HOST=${SICF_DB_HOST}
DB_PORT=${SICF_DB_PORT}
DB_DATABASE=${DB_NAME}
DB_USERNAME=${DB_USER}
DB_PASSWORD=${DB_PASS}

# Sesión propia: cookie distinta y limitada a ${URL_PATH} para no chocar con la del SICF
SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
SESSION_COOKIE=portalkn_session
SESSION_PATH=${URL_PATH}
SESSION_DOMAIN=null
SESSION_SECURE_COOKIE=false
SESSION_HTTP_ONLY=true
SESSION_SAME_SITE=lax

CACHE_STORE=database
CACHE_PREFIX=portalkn_
QUEUE_CONNECTION=database
FILESYSTEM_DISK=local
BCRYPT_ROUNDS=12
# Acepta las claves Argon2 del portal anterior y las convierte a bcrypt al entrar
HASH_VERIFY=false

MAIL_MAILER=log

# Copia del portal viejo (solo lectura) para migrar datos
LEGACY_DB_DATABASE=${DB_LEGACY}
LEGACY_DB_PREFIX=

# Integración con el SICF-RD (firma HMAC; cada sentido con su clave)
SICF_API_URL=
SICF_API_SECRET=${outbound}
PORTALKN_INBOUND_SECRET_SICF=${inbound}
EOF
  install -m 640 -o root -g "$APP_USER" "$tmp" "$envf"; rm -f "$tmp"
  if [[ -z $key ]]; then (cd "$APP_DIR" && php artisan key:generate --force >/dev/null); fi
  chown root:"$APP_USER" "$envf"; chmod 640 "$envf"
  ok ".env escrito (640, legible solo por root y ${APP_USER})"
}

sync_code() {
  rsync -a --exclude='.env' "$SRC_DIR"/ "$APP_DIR"/
  mkdir -p "$APP_DIR/deploy"; cp -a "$PKG_DIR/deploy/." "$APP_DIR/deploy/"
  for f in README_FASE1.md README_FASE2.md README_FASE3.md README_FASE4.md CHANGELOG.md INTEGRACION_SICF.md; do [[ -f $PKG_DIR/$f ]] && cp -a "$PKG_DIR/$f" "$APP_DIR/" || true; done
  # Restos del esqueleto que no aplican
  rm -f "$APP_DIR/database/database.sqlite"
}

fix_permissions() {
  chown -R root:"$APP_USER" "$APP_DIR"
  find "$APP_DIR" -path "$APP_DIR/vendor" -prune -o -type d -exec chmod 755 {} +
  find "$APP_DIR" -path "$APP_DIR/vendor" -prune -o -type f -exec chmod 644 {} +
  chmod 755 "$APP_DIR/artisan" "$APP_DIR/deploy/"*.sh 2>/dev/null || true
  chown -R "$APP_USER":"$APP_USER" "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"
  chmod -R ug+rwX,o-rwx "$APP_DIR/storage" "$APP_DIR/bootstrap/cache"
  chown root:"$APP_USER" "$APP_DIR/.env"; chmod 640 "$APP_DIR/.env"
  ok "Permisos: código de root, solo storage/ y bootstrap/cache escribibles por ${APP_USER}"
}

run_tests() {
  if [[ $SKIP_TESTS -eq 1 ]]; then warn "Pruebas omitidas (--skip-tests)"; return; fi
  step "Pruebas automáticas (base ${DB_TEST}; nunca la real ni la del SICF)"
  # Las cachés de la versión anterior (rutas, configuración, vistas) no deben usarse en las pruebas.
  clear_caches
  if ! (cd "$APP_DIR" && as_app php artisan test) 2>&1 | tee -a "$LOG_FILE"; then
    die "Hay pruebas fallidas. Nada nuevo se publicó (en una actualización el portal queda en mantenimiento; el SICF no se afecta). Envíe ${LOG_FILE} para revisarlo."
  fi
  ok "Todas las pruebas pasaron"
}

clear_caches() {
  for c in config:clear route:clear view:clear event:clear; do artisan "$c" >/dev/null 2>&1 || true; done
}

optimize() {
  artisan config:cache >/dev/null; artisan route:cache >/dev/null; artisan view:cache >/dev/null
  ok "Cachés de configuración, rutas y vistas"
}

write_cron() {
  cat > "$CRON_FILE" <<EOF
# Portal KN 2.0 — tareas programadas
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * ${APP_USER} cd ${APP_DIR} && php artisan schedule:run >> /dev/null 2>&1
35 2 * * * root ${APP_DIR}/deploy/backup.sh >> /var/log/${APP_NAME}-backup.log 2>&1
EOF
  chmod 644 "$CRON_FILE"
  ok "Cron: programador de Laravel y respaldo diario 2:35 a. m. en ${BACKUP_DIR}"
}

ensure_superuser() {
  local count; count="$(sql_root "SELECT COUNT(*) FROM \`${DB_NAME}\`.users u JOIN \`${DB_NAME}\`.role_user ru ON ru.user_id=u.id JOIN \`${DB_NAME}\`.roles r ON r.id=ru.role_id WHERE r.slug='superusuario' AND u.is_active=1")"
  if [[ "${count:-0}" -gt 0 ]]; then ok "Superusuario activo: sí (${count})"; return; fi
  warn "No hay superusuario activo."
  if [[ -t 0 ]]; then
    read -r -p "  Usuario para el superusuario (p. ej. su usuario del portal viejo): " su
    if [[ -n $su ]] && artisan portalkn:assign-role "$su" superusuario --bootstrap 2>>"$LOG_FILE"; then
      ok "Rol superusuario asignado a ${su}"; return
    fi
    read -r -p "  Nombre completo para crear un superusuario nuevo: " sn
    read -r -p "  Usuario (login): " su
    [[ -n $su && -n $sn ]] && artisan portalkn:make-user "$su" "$sn" --role=superusuario
  else
    echo "    Ejecute:  sudo -u ${APP_USER} php ${APP_DIR}/artisan portalkn:make-user <usuario> \"<Nombre>\" --role=superusuario"
  fi
}

# 2.38 · usuario «admin» por defecto (rol Administrador). La contraseña se escribe aquí, en el servidor; no va en el código.
ensure_admin() {
  local n; n="$(sql_root "SELECT COUNT(*) FROM \`${DB_NAME}\`.users WHERE username='admin'")"
  if [[ "${n:-0}" -gt 0 ]]; then ok "Usuario admin: ya existe"; return; fi
  if [[ -t 0 ]]; then
    local p1 p2
    echo "  Se va a crear el usuario «admin» (Administrador: revisa los reportes FTTH de los técnicos)."
    read -r -s -p "  Contraseña para admin (mínimo 8 caracteres): " p1; echo
    read -r -s -p "  Repítala: " p2; echo
    if [[ -n $p1 && $p1 == "$p2" && ${#p1} -ge 8 ]]; then
      printf '%s\n' "$p1" | (cd "$APP_DIR" && as_app php artisan portalkn:ensure-admin --password-stdin) && ok "Usuario admin creado" && return
    fi
    warn "Las contraseñas no coinciden o son muy cortas: se crea con una contraseña temporal."
  fi
  artisan portalkn:ensure-admin || warn "No se pudo crear el usuario admin"
}

verify() {
  step "Verificación final"
  local c1 c2 c3; c1="$(http_code ${URL_PATH}/login)"; c2="$(http_code ${URL_PATH}/css/portal.css)"; c3="$(http_code /)"
  [[ $c1 == 200 ]] && ok "Portal: http://${SERVER_IP}${URL_PATH}/login → 200" || bad "Portal login responde ${c1}"
  [[ $c2 == 200 ]] && ok "Archivos estáticos → 200" || bad "CSS responde ${c2}"
  ok "SICF en / → ${c3}"
  [[ $(http_code ${URL_PATH}/.env) != 200 ]] && ok ".env no accesible desde la web" || bad ".env expuesto"
  [[ $(http_code ${URL_PATH}/index.php/../../.env) != 200 ]] || bad "ruta transversal expuesta"
  if artisan portalkn:api-selftest >>"$LOG_FILE" 2>&1; then ok "API firmada para el SICF responde"; else warn "La prueba de la API firmada falló (ver ${LOG_FILE})"; fi
}

# ------------------------------------------------------------------- modos
do_install() {
  check || die "Corrija los problemas del diagnóstico antes de instalar."
  exec > >(tee -a "$LOG_FILE") 2>&1
  [[ $CLEAN_OLD -eq 1 ]] && clean_old
  if grep -qsE "location[^{]*${URL_PATH}" /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*.conf 2>/dev/null && ! grep -qsF "$MARKER" /etc/nginx/sites-enabled/* 2>/dev/null; then
    die "Hay otra location ${URL_PATH} en Nginx. Use --clean-old."
  fi
  local resume=0
  if [[ -f $APP_DIR/artisan ]]; then
    if grep -qsF "$MARKER" /etc/nginx/sites-enabled/* 2>/dev/null; then die "${APP_DIR} ya está instalado y publicado; use --update."; fi
    resume=1
  elif [[ -d $APP_DIR && -n "$(ls -A "$APP_DIR" 2>/dev/null)" ]]; then
    die "${APP_DIR} existe y no está vacía."
  fi

  step "Usuario del sistema ${APP_USER}"
  id "$APP_USER" >/dev/null 2>&1 || useradd --system --home-dir "$APP_DIR" --shell /usr/sbin/nologin "$APP_USER"
  ok "Usuario ${APP_USER} (sin shell)"

  step "Laravel 13 + código de la Fase 1"
  mkdir -p "$(dirname "$APP_DIR")"
  if [[ $resume -eq 1 ]]; then
    warn "Instalación anterior sin publicar: se reanuda (se conserva la base de datos y el .env)"
    (cd "$APP_DIR" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist --no-scripts >>"$LOG_FILE" 2>&1)
  else
    COMPOSER_ALLOW_SUPERUSER=1 composer create-project --no-interaction --prefer-dist --no-scripts "$LARAVEL_CONSTRAINT" "$APP_DIR" >>"$LOG_FILE" 2>&1
  fi
  ok "Esqueleto Laravel $(cd "$APP_DIR" && php artisan --version 2>/dev/null | awk '{print $3}')"
  sync_code; ok "Código de la Fase 1 copiado"
  (cd "$APP_DIR" && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload -o --no-interaction >>"$LOG_FILE" 2>&1)
  (cd "$APP_DIR" && php artisan package:discover >>"$LOG_FILE" 2>&1)

  setup_database
  write_env
  fix_permissions

  step "Migraciones y datos base"
  artisan migrate --force
  artisan db:seed --force >/dev/null; ok "Permisos y roles de puesto sembrados"
  ensure_admin
  ensure_triggers

  run_tests
  [[ -n $LEGACY_DUMP ]] && import_legacy_dump "$LEGACY_DUMP"
  ensure_superuser
  optimize
  write_pool
  attach_nginx
  write_cron
  cp -a "$PKG_DIR/deploy/backup.sh" "$APP_DIR/deploy/backup.sh"; chmod 750 "$APP_DIR/deploy/backup.sh"
  install -m 755 "$PKG_DIR/deploy/portalkn.sh" /usr/local/sbin/portalkn 2>/dev/null && ok "Comando portalkn (verificar / aplicar) actualizado" || true
  setup_face
  verify
  echo
  echo "${G}${B}Portal KN instalado:${N} http://${SERVER_IP}${URL_PATH}"
  echo "Clave para el SICF (PORTALKN_INBOUND_SECRET_SICF) guardada en ${APP_DIR}/.env — se usará en la integración."
  echo "Registro: ${LOG_FILE}"
}

do_update() {
  [[ -f $APP_DIR/artisan ]] || die "No hay instalación en ${APP_DIR}; use --install."
  exec > >(tee -a "$LOG_FILE") 2>&1
  step "Actualizando código"
  mkdir -p "$BACKUP_DIR/$STAMP"
  "$DUMP_CLI" -uroot --protocol=socket --single-transaction --routines --triggers "$DB_NAME" 2>>"$LOG_FILE" | gzip > "$BACKUP_DIR/$STAMP/${DB_NAME}.sql.gz"
  ok "Respaldo previo de ${DB_NAME} en ${BACKUP_DIR}/${STAMP}"
  artisan down --retry=30 >/dev/null || true
  sync_code
  rm -f "$APP_DIR"/bootstrap/cache/{config,routes-v7,events,services,packages}.php
  (cd "$APP_DIR" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist -o >>"$LOG_FILE" 2>&1)
  (cd "$APP_DIR" && php artisan package:discover >>"$LOG_FILE" 2>&1)
  fix_permissions
  artisan migrate --force
  artisan db:seed --force >/dev/null
  ensure_admin
  ensure_triggers
  run_tests   # si fallan, el portal queda en mantenimiento (el SICF no se ve afectado)
  if [[ "$(sql_root "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='${DB_LEGACY}' AND TABLE_NAME='employees'")" -gt 0 ]]; then
    step "Fichas de empleados del portal anterior (idempotente)"
    artisan portalkn:import-legacy-employees
    step "Mapa FTTH, vehículos y documentos del portal anterior (solo la primera vez)"
    artisan portalkn:import-legacy --once || warn "No se pudo traer todo del portal anterior: vea Administración → Migración"
  fi
  step "Autoaprobación de gastos reservada al superusuario imontero (solo si nadie la tiene)"
  artisan portalkn:self-approve imontero --if-none || warn "No se dio la autoaprobación (¿imontero no es superusuario?)"
  optimize
  artisan up >/dev/null
  cp -a "$PKG_DIR/deploy/backup.sh" "$APP_DIR/deploy/backup.sh"; chmod 750 "$APP_DIR/deploy/backup.sh"
  install -m 755 "$PKG_DIR/deploy/portalkn.sh" /usr/local/sbin/portalkn 2>/dev/null && ok "Comando portalkn (verificar / aplicar) actualizado" || true
  refresh_pool
  refresh_snippet
  setup_face
  verify
  publish_https
}

# 2.49 · Motor del acceso facial (entorno Python propio en /opt/portal-kn-face; si falla, solo se entra con contraseña)
setup_face() {
  step "Acceso facial (motor en /opt/portal-kn-face)"
  APP_USER="$APP_USER" bash "$PKG_DIR/deploy/face/setup-face.sh" || warn "El acceso facial queda desactivado por ahora (el portal funciona igual con contraseña). Reintente con: sudo portalkn rostro"
  install -m 750 "$PKG_DIR/deploy/face/setup-face.sh" "$APP_DIR/deploy/face/setup-face.sh" 2>/dev/null || { mkdir -p "$APP_DIR/deploy/face" && cp -a "$PKG_DIR/deploy/face/." "$APP_DIR/deploy/face/"; }
}

# 2.27 · /portal por https dentro de Tailscale (no toca Nginx ni el SICF; si falla, el portal sigue por http)
publish_https() {
  step "HTTPS por Tailscale (solo /portal)"
  install -m 750 "$PKG_DIR/deploy/tailscale-https.sh" "$APP_DIR/deploy/tailscale-https.sh" 2>/dev/null || true
  bash "$PKG_DIR/deploy/tailscale-https.sh" || warn "No se pudo publicar por https: el portal sigue por http. Pruebe: sudo portalkn https"
}

do_uninstall() {
  exec > >(tee -a "$LOG_FILE") 2>&1
  step "Desinstalando (se conservan la base de datos y ${APP_DIR})"
  detach_nginx; ok "Nginx sin /portal; SICF responde $(http_code /)"
  [[ -f $POOL_FILE ]] && { mv "$POOL_FILE" "$BACKUP_DIR/$STAMP-pool.conf" 2>/dev/null || rm -f "$POOL_FILE"; "$FPM_BIN" -t >/dev/null 2>&1 && systemctl reload "$FPM_SERVICE"; ok "Pool retirado"; }
  rm -f "$CRON_FILE"; ok "Cron retirado"
  echo "Para borrar también los datos (irreversible):  sudo mariadb -e 'DROP DATABASE ${DB_NAME}; DROP DATABASE ${DB_TEST}; DROP DATABASE ${DB_LEGACY};'  y  sudo rm -rf ${APP_DIR}"
}

# --------------------------------------------------------------------- main
need_root
mkdir -p "$BACKUP_DIR"; touch "$LOG_FILE"; chmod 600 "$LOG_FILE"
echo "---- ${STAMP} ${MODE} ----" >> "$LOG_FILE"
detect
case "$MODE" in
  check) check || exit 1 ;;
  install) do_install ;;
  update) do_update ;;
  uninstall) do_uninstall ;;
  import) [[ -f $APP_DIR/artisan ]] || die "Instale primero."; import_legacy_dump "$LEGACY_DUMP"; ensure_superuser ;;
esac
