#!/usr/bin/env bash
# =============================================================================
#  Portal KN · publicar /portal por HTTPS dentro de la red Tailscale
#
#  Usa «tailscale serve»: Tailscale pone el certificado (https://<servidor>.<tailnet>.ts.net) y entrega cada petición
#  al Nginx local por HTTP. Solo se publica la ruta /portal: el SICF no se toca, no se reinicia y no queda expuesto.
#  Es idempotente: se puede correr las veces que haga falta.
#
#     sudo portalkn https              # publicar y comprobar
#     sudo portalkn https --quitar     # dejar de publicar /portal por https (el acceso http sigue igual)
#
#  Requisito (una sola vez, en https://login.tailscale.com/admin/dns): MagicDNS y «HTTPS Certificates» activados.
# =============================================================================
set -uo pipefail

APP_DIR="/var/www/portal-kn"
APP_USER="portalkn"
ENV_FILE="${APP_DIR}/.env"
MOUNT="/portal"
SERVER_IP="${PORTALKN_IP:-192.168.25.247}"

if [[ -t 1 ]]; then G=$'\e[32m'; Y=$'\e[33m'; B=$'\e[1m'; N=$'\e[0m'; else G=""; Y=""; B=""; N=""; fi
ok()   { echo "  ${G}✔${N} $*"; }
warn() { echo "  ${Y}!${N} $*"; }

[[ $EUID -eq 0 ]] || { echo "Ejecute con sudo: sudo portalkn https"; exit 1; }

set_env() {   # set_env CLAVE valor  (agrega o reemplaza, sin mostrar nada más del .env)
  [[ -f $ENV_FILE ]] || return 0
  if grep -qE "^$1=" "$ENV_FILE"; then sed -i "s#^$1=.*#$1=$2#" "$ENV_FILE"; else printf '%s=%s\n' "$1" "$2" >> "$ENV_FILE"; fi
}
refresh_config() {
  [[ -f $APP_DIR/artisan ]] || return 0
  (cd "$APP_DIR" && sudo -u "$APP_USER" php artisan config:cache >/dev/null 2>&1) || true
}

if ! command -v tailscale >/dev/null 2>&1; then warn "Tailscale no está instalado en este servidor: se sigue solo por http."; exit 0; fi
STATUS="$(tailscale status --json 2>/dev/null)" || { warn "Tailscale no está conectado (tailscale up): se sigue solo por http."; exit 0; }
HOST="$(printf '%s' "$STATUS" | php -r '$j = json_decode(stream_get_contents(STDIN), true); echo rtrim((string) ($j["Self"]["DNSName"] ?? ""), ".");' 2>/dev/null)"
if [[ -z $HOST || $HOST != *.ts.net ]]; then
  warn "El servidor no tiene nombre MagicDNS (*.ts.net). Active MagicDNS en https://login.tailscale.com/admin/dns"; exit 0
fi
URL="https://${HOST}${MOUNT}"

if [[ "${1:-}" == "--quitar" ]]; then
  tailscale serve --https=443 --set-path="$MOUNT" off >/dev/null 2>&1 && ok "Se dejó de publicar ${URL}" || warn "No estaba publicado"
  set_env PORTALKN_FORCE_HTTPS no; refresh_config
  exit 0
fi

# 1) ¿A qué dirección local responde el portal con el nombre de Tailscale? (Nginx del SICF con el include de /portal)
TARGET=""
for t in "http://127.0.0.1:80" "http://${SERVER_IP}:80"; do
  code="$(curl -s -o /dev/null -w '%{http_code}' -H "Host: ${HOST}" --max-time 8 "${t}${MOUNT}/login" || true)"
  if [[ $code == 200 ]]; then TARGET="$t"; break; fi
done
if [[ -z $TARGET ]]; then
  warn "Nginx no entrega ${MOUNT}/login con el nombre ${HOST}: no se publicó por https (el portal sigue por http)."; exit 0
fi

# 2) Publicar solo /portal (se agrega a lo que ya publique «tailscale serve»; no se borra nada)
if tailscale serve status --json 2>/dev/null | grep -q "\"${MOUNT}\""; then
  ok "Ya estaba publicado: ${URL}"
else
  out="$(timeout 30 tailscale serve --bg --https=443 --set-path="$MOUNT" "${TARGET}${MOUNT}" 2>&1)"; rc=$?
  if [[ $rc -ne 0 ]]; then
    link="$(printf '%s' "$out" | grep -oE 'https://login\.tailscale\.com[^ ]*' | head -1)"
    warn "Tailscale no aceptó publicar por https (${rc}). ${link:+Active «Serve/HTTPS» aquí: ${link} y vuelva a correr: sudo portalkn https}"
    printf '%s\n' "$out" | sed 's/^/      /' | head -5
    exit 0
  fi
  ok "Publicado ${URL}  →  ${TARGET}${MOUNT}"
fi

# 3) El portal usa esa dirección para ofrecer https y enviar allí a quien entra por la IP de Tailscale
set_env PORTALKN_SECURE_URL "$URL"
set_env PORTALKN_FORCE_HTTPS tailscale
refresh_config
ok "Quien entre por http://$(tailscale ip -4 2>/dev/null | head -1)${MOUNT} pasará solo a ${URL}"
ok "La red local (http://${SERVER_IP}${MOUNT}) sigue igual. Cuando todas las PC tengan Tailscale: PORTALKN_FORCE_HTTPS=todos en ${ENV_FILE}"
echo
echo "  ${B}Portal seguro:${N} ${URL}   (desde cualquier equipo conectado a Tailscale)"
echo "  El primer acceso puede tardar unos segundos mientras Tailscale emite el certificado."
