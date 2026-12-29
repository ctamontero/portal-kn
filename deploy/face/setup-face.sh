#!/usr/bin/env bash
# 2.49 · Motor del acceso facial del Portal KN. Todo queda en /opt/portal-kn-face (entorno Python propio):
# no instala paquetes del sistema, no toca Nginx, PHP ni el SICF. Si algo falla, el portal sigue igual
# y solo el acceso facial queda desactivado (se entra con contraseña).
set -uo pipefail
SRC="$(cd "$(dirname "$0")" && pwd)"
DIR="${FACE_DIR:-/opt/portal-kn-face}"
APP_USER="${APP_USER:-portalkn}"
YUNET_SHA=8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4
SFACE_SHA=0ba9fbfa01b5270c96627c4ef784da859931e02f04419c829e83484087c34e79
ZOO=https://media.githubusercontent.com/media/opencv/opencv_zoo/main/models
say() { echo "  $*"; }
fail() { echo "  ✗ $*"; exit 1; }

command -v python3 >/dev/null || fail "Falta python3"
mkdir -p "$DIR/models"
if [[ ! -x $DIR/venv/bin/pip ]]; then
  rm -rf "$DIR/venv"
  python3 -m venv "$DIR/venv" >/dev/null 2>&1 && [[ -x $DIR/venv/bin/pip ]] || { rm -rf "$DIR/venv"; fail "No se pudo crear el entorno Python (instale python3-venv: sudo apt install -y python3-venv)"; }
fi
"$DIR/venv/bin/python" -c "import cv2, numpy" 2>/dev/null || {
  "$DIR/venv/bin/pip" install -q --disable-pip-version-check opencv-python-headless numpy >/dev/null 2>&1 || fail "No se pudo instalar OpenCV en el entorno (¿hay Internet?)"
}
get() { # get destino sha256 url [url...]
  local dest=$1 sha=$2; shift 2
  [[ -s $dest ]] && [[ $(sha256sum "$dest" | cut -d' ' -f1) == "$sha" ]] && return 0
  for u in "$@"; do
    curl -fsSL --retry 2 -m 300 -o "$dest.tmp" "$u" 2>/dev/null && [[ $(sha256sum "$dest.tmp" | cut -d' ' -f1) == "$sha" ]] && { mv "$dest.tmp" "$dest"; return 0; }
  done
  rm -f "$dest.tmp"; return 1
}
get "$DIR/models/face_detection_yunet_2023mar.onnx" $YUNET_SHA "$ZOO/face_detection_yunet/face_detection_yunet_2023mar.onnx" \
  "https://github.com/ShiqiYu/libfacedetection.train/raw/02246e79b1e976c83d1e135a85e0628120c93769/onnx/yunet_s_640_640.onnx" || fail "No se pudo descargar el detector de caras (YuNet)"
get "$DIR/models/face_recognition_sface_2021dec.onnx" $SFACE_SHA "$ZOO/face_recognition_sface/face_recognition_sface_2021dec.onnx" \
  "https://github.com/opencv/opencv_zoo/raw/main/models/face_recognition_sface/face_recognition_sface_2021dec.onnx" || fail "No se pudo descargar el reconocedor de caras (SFace)"
install -m 755 "$SRC/kn_face.py" "$DIR/kn_face.py"
chown -R root:root "$DIR"; chmod -R a+rX "$DIR"
out=$(sudo -u "$APP_USER" "$DIR/venv/bin/python" "$DIR/kn_face.py" selftest 2>/dev/null) || fail "La prueba del motor facial falló: $out"
say "✓ Motor facial listo ($out)"
