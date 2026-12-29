#!/usr/bin/env bash
# =============================================================================
#  portalkn · actualizar el Portal KN desde GitHub en dos pasos
#
#    sudo portalkn llave        # una sola vez: crea la llave de solo lectura para GitHub
#    sudo portalkn verificar    # baja la última versión aprobada y corre TODAS las pruebas en una
#                               # copia aparte. No toca el portal en uso, sus datos ni el SICF.
#    sudo portalkn aplicar      # publica exactamente lo verificado (respaldo, migraciones, pruebas)
#    sudo portalkn estado       # qué versión está instalada, cuál se verificó y cuál hay en GitHub
#    sudo portalkn https        # publica /portal por https en Tailscale (https://<servidor>.<tailnet>.ts.net/portal)
#
#  Opcional:  sudo portalkn verificar <rama|commit>   (por defecto: main)
# =============================================================================
set -Eeuo pipefail

REPO_SSH="git@github-portalkn:ctamontero/portal-kn.git"
APP_DIR="/var/www/portal-kn"
APP_USER="portalkn"
HOME_DIR="/var/lib/portal-kn"
REPO_DIR="${HOME_DIR}/repo"
STAGE_APP="${HOME_DIR}/verificacion"
VERIFIED="${HOME_DIR}/verificado"
APPLIED="${HOME_DIR}/aplicado"
KEY="/root/.ssh/portalkn_github"
LOG="/var/log/portal-kn-verificar.log"
MAX_AGE_HOURS=24

if [[ -t 1 ]]; then B=$'\e[1m'; G=$'\e[32m'; Y=$'\e[33m'; R=$'\e[31m'; N=$'\e[0m'; else B=""; G=""; Y=""; R=""; N=""; fi
ok()   { echo "  ${G}✔${N} $*"; }
warn() { echo "  ${Y}!${N} $*"; }
step() { echo; echo "${B}== $* ==${N}"; }
die()  { echo "${R}ERROR:${N} $*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "Ejecute con sudo:  sudo portalkn ${1:-estado}"
# La carpeta es de root, pero el usuario del portal debe poder entrar para correr las pruebas de la copia.
mkdir -p "$HOME_DIR"; chown root:"$APP_USER" "$HOME_DIR"; chmod 750 "$HOME_DIR"

ssh_config() {
  mkdir -p /root/.ssh; chmod 700 /root/.ssh
  if ! grep -qs "Host github-portalkn" /root/.ssh/config; then
    cat >> /root/.ssh/config <<EOF

# Portal KN: llave de solo lectura del repositorio ctamontero/portal-kn
Host github-portalkn
  HostName github.com
  User git
  IdentityFile ${KEY}
  IdentitiesOnly yes
EOF
    chmod 600 /root/.ssh/config
  fi
  ssh-keyscan -t ed25519 github.com 2>/dev/null >> /root/.ssh/known_hosts || true
  sort -u -o /root/.ssh/known_hosts /root/.ssh/known_hosts
}

cmd_llave() {
  ssh_config
  if [[ ! -f $KEY ]]; then
    ssh-keygen -t ed25519 -N "" -C "portal-kn@$(hostname)" -f "$KEY" >/dev/null
    ok "Llave creada (la privada se queda en este servidor: ${KEY})"
  else
    ok "La llave ya existía"
  fi
  echo
  echo "${B}Llave PÚBLICA (esta sí se puede compartir):${N}"
  cat "${KEY}.pub"
  echo
  echo "Agréguela en GitHub → ctamontero/portal-kn → Settings → Deploy keys → Add deploy key"
  echo "(título: SICF-STG, SIN marcar «Allow write access»), o envíesela a Claude para que la agregue."
  echo "Luego:  sudo portalkn verificar"
}

fetch_repo() {
  [[ -f $KEY ]] || die "Falta la llave. Ejecute primero:  sudo portalkn llave"
  ssh_config
  if [[ ! -d $REPO_DIR/.git ]]; then
    git clone -q "$REPO_SSH" "$REPO_DIR" || die "No se pudo bajar el repositorio. ¿Agregó la llave pública en GitHub (Deploy keys)?"
  fi
  git -C "$REPO_DIR" fetch -q --prune origin || die "No se pudo conectar con GitHub."
}

version_of() { grep -oE "'version' => '[^']+'" "$1/config/portalkn.php" 2>/dev/null | cut -d"'" -f4 || echo "?"; }

cmd_verificar() {
  local ref="${1:-main}"
  exec > >(tee -a "$LOG") 2>&1
  echo "---- $(date '+%F %T') verificar ${ref} ----" >> "$LOG"
  [[ -f $APP_DIR/artisan ]] || die "No hay portal instalado en ${APP_DIR}."
  step "Bajando la versión de GitHub (${ref})"
  fetch_repo
  local sha
  sha="$(git -C "$REPO_DIR" rev-parse --verify -q "origin/${ref}^{commit}" || git -C "$REPO_DIR" rev-parse --verify -q "${ref}^{commit}")" \
    || die "No existe la rama o commit «${ref}» en GitHub."
  git -C "$REPO_DIR" checkout -q --detach "$sha"
  chmod 700 "$REPO_DIR"
  ok "Commit ${sha:0:9} · $(git -C "$REPO_DIR" log -1 --format='%s' "$sha")"
  # Si esta versión trae un comando portalkn más nuevo, se instala y se sigue con él (una sola vez).
  local self="/usr/local/sbin/portalkn"
  if [[ -z ${PORTALKN_UPDATED:-} && -f $REPO_DIR/deploy/portalkn.sh ]] && ! cmp -s "$REPO_DIR/deploy/portalkn.sh" "$self"; then
    install -m 755 "$REPO_DIR/deploy/portalkn.sh" "$self"
    ok "Comando portalkn actualizado desde GitHub; continúa con la versión nueva"
    PORTALKN_UPDATED=1 exec "$self" verificar "$ref"
  fi
  ok "Versión $(version_of "$REPO_DIR/src") (instalada: $(version_of "$APP_DIR"))"

  step "Copia de verificación (el portal en uso no se toca)"
  rm -f "$VERIFIED"
  mkdir -p "$STAGE_APP"
  rsync -a --delete --exclude='storage/logs/*' --exclude='storage/app/*' --exclude='storage/framework/sessions/*' "$APP_DIR"/ "$STAGE_APP"/
  rsync -a --exclude='.env' "$REPO_DIR/src"/ "$STAGE_APP"/
  mkdir -p "$STAGE_APP"/storage/{app/public,logs,framework/{cache/data,sessions,views,testing}}
  rm -f "$STAGE_APP"/bootstrap/cache/{config,routes-v7,events,services,packages}.php
  (cd "$STAGE_APP" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-interaction --prefer-dist -o -q) || die "composer install falló en la copia."
  (cd "$STAGE_APP" && php artisan package:discover -q)
  # código de root, legible por el usuario del portal (grupo); solo storage/ y bootstrap/cache escribibles
  chown -R root:"$APP_USER" "$STAGE_APP"
  chmod -R u+rwX,g+rX,g-w,o-rwx "$STAGE_APP"
  chown -R "$APP_USER":"$APP_USER" "$STAGE_APP/storage" "$STAGE_APP/bootstrap/cache"
  ok "Copia lista en ${STAGE_APP}"

  step "Pruebas automáticas (base portal_kn_testing; nunca la real ni la del SICF)"
  (cd "$STAGE_APP" && sudo -u "$APP_USER" -H php artisan optimize:clear -q || true)
  if ! (cd "$STAGE_APP" && sudo -u "$APP_USER" -H php artisan test); then
    echo
    die "Hay pruebas fallidas: NO se puede aplicar. El portal en uso sigue igual. Registro: ${LOG}"
  fi
  printf 'sha=%s\nref=%s\nversion=%s\nfecha=%s\n' "$sha" "$ref" "$(version_of "$REPO_DIR/src")" "$(date '+%F %T')" > "$VERIFIED"
  echo
  echo "${G}${B}Lista para aplicar:${N} versión $(version_of "$REPO_DIR/src") (commit ${sha:0:9})."
  echo "Para publicarla:  ${B}sudo portalkn aplicar${N}"
}

cmd_aplicar() {
  [[ -f $VERIFIED ]] || die "No hay una versión verificada. Ejecute primero:  sudo portalkn verificar"
  local sha ver fecha age
  sha="$(grep '^sha=' "$VERIFIED" | cut -d= -f2)"; ver="$(grep '^version=' "$VERIFIED" | cut -d= -f2)"; fecha="$(grep '^fecha=' "$VERIFIED" | cut -d= -f2-)"
  age=$(( ( $(date +%s) - $(date -d "$fecha" +%s) ) / 3600 ))
  [[ $age -lt $MAX_AGE_HOURS ]] || die "La verificación tiene ${age} horas. Vuelva a ejecutar:  sudo portalkn verificar"
  git -C "$REPO_DIR" cat-file -e "${sha}^{commit}" 2>/dev/null || die "No se encuentra el commit verificado; verifique de nuevo."
  step "Aplicando la versión ${ver} (commit ${sha:0:9}, verificada el ${fecha})"
  local pkg="${HOME_DIR}/paquete-${sha:0:12}"
  rm -rf "$pkg"; mkdir -p "$pkg"
  git -C "$REPO_DIR" archive "$sha" | tar -x -C "$pkg"
  chmod +x "$pkg"/deploy/*.sh
  bash "$pkg/deploy/install.sh" --update
  printf 'sha=%s\nversion=%s\nfecha=%s\n' "$sha" "$ver" "$(date '+%F %T')" > "$APPLIED"
  rm -f "$VERIFIED"
  find "$HOME_DIR" -maxdepth 1 -name 'paquete-*' -mtime +7 -exec rm -rf {} + 2>/dev/null || true
  echo
  echo "${G}${B}Portal KN ${ver} publicado.${N}"
}

cmd_estado() {
  echo "${B}Instalada:${N}  $(version_of "$APP_DIR")$( [[ -f $APPLIED ]] && echo " · commit $(grep '^sha=' "$APPLIED" | cut -d= -f2 | cut -c1-9) · $(grep '^fecha=' "$APPLIED" | cut -d= -f2-)")"
  if [[ -f $VERIFIED ]]; then
    echo "${B}Verificada:${N} $(grep '^version=' "$VERIFIED" | cut -d= -f2) · commit $(grep '^sha=' "$VERIFIED" | cut -d= -f2 | cut -c1-9) · $(grep '^fecha=' "$VERIFIED" | cut -d= -f2-)  →  sudo portalkn aplicar"
  else
    echo "${B}Verificada:${N} ninguna pendiente"
  fi
  if [[ -f $KEY && -d $REPO_DIR/.git ]] && git -C "$REPO_DIR" fetch -q origin 2>/dev/null; then
    echo "${B}En GitHub:${N}  $(git -C "$REPO_DIR" show origin/main:src/config/portalkn.php 2>/dev/null | grep -oE "'version' => '[^']+'" | cut -d"'" -f4)$(git -C "$REPO_DIR" log -1 --format=' · commit %h · %s' origin/main)"
  elif [[ ! -f $KEY ]]; then
    echo "${B}En GitHub:${N}  falta la llave  →  sudo portalkn llave"
  fi
}

case "${1:-estado}" in
  llave) cmd_llave ;;
  verificar) shift || true; cmd_verificar "${1:-main}" ;;
  aplicar) cmd_aplicar ;;
  estado) cmd_estado ;;
  https) shift || true; f="${APP_DIR}/deploy/tailscale-https.sh"; [[ -f $f ]] || die "Falta ${f}: aplique la versión 2.27 o superior."; bash "$f" "$@" ;;
  rostro) f="${APP_DIR}/deploy/face/setup-face.sh"; [[ -f $f ]] || die "Falta ${f}: aplique la versión 2.49 o superior."; APP_USER=portalkn bash "$f" ;;
  -h|--help|ayuda) sed -n '2,14p' "$0" ;;
  *) die "Uso: sudo portalkn {llave|verificar [rama]|aplicar|estado|https|rostro}" ;;
esac
