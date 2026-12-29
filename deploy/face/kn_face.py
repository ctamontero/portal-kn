#!/usr/bin/env python3
"""Motor facial del Portal KN (2.49). Lo llama el portal en cada registro o inicio de sesión facial.
Detecta la cara (YuNet, licencia MIT) y calcula su huella numérica (SFace, Apache 2.0) con OpenCV.
No guarda nada: lee las fotos que recibe y responde JSON por la salida estándar.
  kn_face.py selftest
  kn_face.py analyze FOTO [FOTO...]
"""
import json, os, sys
import numpy as np
import cv2

HERE = os.path.dirname(os.path.abspath(__file__))
DET = os.path.join(HERE, 'models', 'face_detection_yunet_2023mar.onnx')
REC = os.path.join(HERE, 'models', 'face_recognition_sface_2021dec.onnx')
MAX_SIDE = 960


def load(path):
    img = cv2.imread(path, cv2.IMREAD_COLOR)
    if img is None:
        return None
    h, w = img.shape[:2]
    s = MAX_SIDE / max(h, w)
    if s < 1:
        img = cv2.resize(img, (int(w * s), int(h * s)), interpolation=cv2.INTER_AREA)
    return img


def analyze(paths):
    det = cv2.FaceDetectorYN.create(DET, '', (320, 320), 0.75, 0.3, 50)
    rec = cv2.FaceRecognizerSF.create(REC, '')
    out = []
    for p in paths:
        r = {'ok': False}
        img = load(p)
        if img is None:
            r['error'] = 'imagen'
            out.append(r)
            continue
        h, w = img.shape[:2]
        det.setInputSize((w, h))
        _, faces = det.detect(img)
        faces = [] if faces is None else list(faces)
        r['faces'] = len(faces)
        if not faces:
            r['error'] = 'sin_cara'
            out.append(r)
            continue
        f = max(faces, key=lambda x: x[2] * x[3])
        x, y, fw, fh = [float(v) for v in f[:4]]
        re_, le = f[4:6], f[6:8]          # ojo derecho e izquierdo (de la persona)
        nose, mr, ml = f[8:10], f[10:12], f[12:14]
        eyes = (re_ + le) / 2
        eye_dist = float(np.linalg.norm(le - re_)) or 1.0
        mouth = (mr + ml) / 2
        # giro horizontal: cuánto se aparta la nariz del centro de los ojos (0 = de frente)
        yaw = float((nose[0] - eyes[0]) / eye_dist)
        pitch = float((nose[1] - eyes[1]) / max(1.0, float(mouth[1] - eyes[1])))
        x0, y0 = max(0, int(x)), max(0, int(y))
        crop = cv2.cvtColor(img[y0:int(y + fh), x0:int(x + fw)], cv2.COLOR_BGR2GRAY)
        blur = float(cv2.Laplacian(crop, cv2.CV_64F).var()) if crop.size else 0.0
        bright = float(crop.mean()) if crop.size else 0.0
        aligned = rec.alignCrop(img, f)
        feat = rec.feature(aligned).flatten().astype(np.float64)
        feat /= (np.linalg.norm(feat) or 1.0)
        r.update({'ok': True, 'score': round(float(f[14]), 3), 'box': [round(x), round(y), round(fw), round(fh)],
                  'width': w, 'height': h, 'face_ratio': round(fw / w, 3), 'yaw': round(yaw, 3), 'pitch': round(pitch, 3),
                  'eye_dist': round(eye_dist, 1), 'blur': round(blur, 1), 'brightness': round(bright, 1),
                  'embedding': [round(float(v), 6) for v in feat]})
        out.append(r)
    return out


def selftest():
    for m in (DET, REC):
        if not os.path.exists(m):
            return {'ok': False, 'error': 'falta ' + os.path.basename(m)}
    det = cv2.FaceDetectorYN.create(DET, '', (320, 320))
    det.detect(np.zeros((320, 320, 3), np.uint8))
    rec = cv2.FaceRecognizerSF.create(REC, '')
    feat = rec.feature(np.full((112, 112, 3), 128, np.uint8)).flatten()
    return {'ok': feat.size == 128, 'opencv': cv2.__version__, 'dims': int(feat.size)}


if __name__ == '__main__':
    try:
        cmd = sys.argv[1] if len(sys.argv) > 1 else ''
        if cmd == 'selftest':
            res = selftest()
        elif cmd == 'analyze' and len(sys.argv) > 2:
            res = {'ok': True, 'frames': analyze(sys.argv[2:])}
        else:
            res = {'ok': False, 'error': 'uso: selftest | analyze FOTO...'}
    except Exception as e:  # el portal muestra un error genérico y lo deja en el registro
        res = {'ok': False, 'error': type(e).__name__ + ': ' + str(e)[:300]}
    print(json.dumps(res))
    sys.exit(0 if res.get('ok') else 1)
