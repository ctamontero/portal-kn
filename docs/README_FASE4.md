# Portal KN 2.5.0 · Fase 4A — Servidor de la app Android de técnicos

La app Android (Fase 4B) se conecta a esta API. Mismas reglas que la pantalla web del técnico:
solo sus órdenes, un paso a la vez, dirección y mapa desde «En camino», sin facturación, sin notas,
GPS en cada paso y ubicación periódica de lunes a sábado de 8:00 a 20:00.

## Qué incluye
- **Inicio de sesión de la app** con usuario y contraseña del portal. Solo técnicos (permiso `orders.own`)
  con ficha enlazada y sin contraseña temporal pendiente. Se registra en la bitácora de accesos.
- **Sesión por teléfono**: la app guarda un token; el servidor solo guarda su huella (SHA-256).
- **Administración → Teléfonos**: ver los teléfonos conectados (versión de la app, último uso, IP, si recibe avisos)
  y **revocar** uno con motivo (queda en auditoría). Desactivar un usuario o restablecer su contraseña
  desconecta todos sus teléfonos.
- **Ubicaciones sin señal**: la app las guarda y las envía en lote con su hora real (hasta 48 h atrás),
  respetando el horario y sin duplicados.
- **Aviso de orden asignada** (Firebase Cloud Messaging), al asignar desde la oficina o cuando DomISP la trae asignada.
  Se activa al configurar Firebase (abajo). Sin Firebase todo funciona igual, sin avisos.
- Corrección: la bitácora de **Accesos** ahora muestra la IP (antes salía vacía).

## Instalar
```
scp "$HOME\Downloads\portal-kn-2.5.0.zip" deploy@192.168.25.247:~/
cd ~ && rm -rf portal-kn-2.5.0 && unzip -q portal-kn-2.5.0.zip && cd portal-kn-2.5.0
sudo bash deploy/install.sh --update
```

## Activar los avisos (cuando se haga la app)
1. En https://console.firebase.google.com cree un proyecto (p. ej. «Kamsys Técnicos») y agregue una app Android
   con el paquete `com.kamsys.tecnicos`. Descargue `google-services.json` (lo usa la app).
2. Configuración del proyecto → Cuentas de servicio → «Generar nueva clave privada». Descarga un JSON.
3. Cópielo al servidor y protéjalo:
   ```
   sudo install -m 640 -o root -g portalkn firebase.json /var/www/portal-kn/storage/app/private/firebase.json
   echo 'FIREBASE_CREDENTIALS=/var/www/portal-kn/storage/app/private/firebase.json' | sudo tee -a /var/www/portal-kn/.env
   sudo -u portalkn php /var/www/portal-kn/artisan config:cache
   ```
   En Administración → Teléfonos desaparece el aviso «notificaciones apagadas».

## API (para la app) — base `https://<servidor>.<tailnet>.ts.net/portal/api/mobile/v1`
Cabeceras: `Accept: application/json`; después del login, `Authorization: Bearer kn_…`.

| Método | Ruta | Uso |
|---|---|---|
| POST | `/login` | `username`, `password`, `device_name`, `app_version` → `token`, usuario, ficha y configuración (horario de ubicación, aviso de pasos, pasos) |
| POST | `/logout` | desconecta este teléfono |
| GET | `/me` | usuario, ficha, configuración y hora del servidor |
| PUT | `/push-token` | `fcm_token` (y `app_version`) para recibir avisos |
| GET | `/orders` | sus órdenes abiertas y completadas en 7 días; `location` es `null` hasta «En camino» |
| GET | `/orders/{id}` | detalle, evidencias e historia (sin ubicaciones) |
| POST | `/orders/{id}/steps` | `action`: `en_route`, `in_progress`, `evidence_done`, `resolution` (+`resolution`), `complete`, `postpone` (+`until`, `reason`), `resume`; opcional `gps_lat`, `gps_lng`, `gps_acc`. Paso fuera de orden → 409 con el estado actual |
| POST | `/orders/{id}/evidence` | multipart `files[]` (fotos, hasta 12 × 10 MB), `caption`, GPS opcional |
| GET | `/orders/{id}/evidence/{eid}` | la foto |
| GET | `/orders/{id}/service` | datos técnicos del servicio en DomISP (sin facturación); desde «En camino» |
| POST | `/locations` | `points[]`: `lat`, `lng`, `acc`, `recorded_at` (ISO 8601) → `saved` |

Errores: 401 sesión no válida (volver a iniciar sesión), 403 sin permiso, 404 no es suya,
409 paso no permitido, 422 datos inválidos, 429 demasiados intentos.

## Para validar la fase 4A
- [ ] La actualización termina con «Tests: 92 passed».
- [ ] Administración → Teléfonos abre (vacía hasta que exista la app).
- [ ] Accesos muestra la IP de cada entrada.
