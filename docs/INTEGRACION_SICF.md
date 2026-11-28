# Integración Portal KN ⇄ SICF-RD · contrato v1 (Fase 2)

**Decisión (21/11/2026): los datos de cada empleado están repartidos entre los dos sistemas.**
- **SICF-RD (dueño):** salario, cuentas bancarias, TSS, nómina, liquidaciones.
- **Portal KN (dueño):** ficha operativa: nombre, cédula, puesto, área, fecha de ingreso, estado laboral, contacto, usuario del portal.
- **Llave común:** la cédula (11 dígitos, sin guiones). Una vez reconocido, el SICF guarda en el portal su propio id (`sicf_employee_id`).
- El portal **no** comparte teléfono, correo, dirección ni notas.

## Autenticación (ambos sentidos)
Cada petición lleva cuatro cabeceras:

| Cabecera | Valor |
|---|---|
| `X-KN-Client` | `sicf-rd` (cuando el SICF llama al portal) |
| `X-KN-Timestamp` | segundos Unix; se aceptan ±300 s |
| `X-KN-Nonce` | 32 caracteres hex aleatorios, de un solo uso |
| `X-KN-Signature` | `hex(HMAC-SHA256(clave, cadena))` |

`cadena = MÉTODO + "\n" + RUTA[?CONSULTA] + "\n" + TIMESTAMP + "\n" + NONCE + "\n" + hex(SHA256(cuerpo))`

- RUTA es la ruta completa, con `/portal`: `/portal/api/v1/employees?status=active`. La consulta se firma tal cual viaja.
- Cuerpo vacío en GET (`sha256("")`). En PUT, el JSON exacto que se envía.
- La clave del SICF hacia el portal es `PORTALKN_INBOUND_SECRET_SICF` (en `/var/www/portal-kn/.env`). En el SICF se guarda en su propio `.env`; nunca en el código ni en Git.

Respuestas de error: `401` (firma, reloj, nonce repetido), `404`, `409` (conflicto), `422` (datos), todas en JSON `{success:false, message}`.

## Endpoints del portal (base `http://192.168.25.247/portal/api/v1`)

### `GET /employees`
Parámetros opcionales: `status` (`active`, `suspended`, `inactive`, `terminated`) y `updated_since` (fecha/hora ISO).
```json
{"success":true,"count":1,"data":[{"id":5,"code":"103","first_name":"Juan","last_name":"Gómez",
 "full_name":"Juan Gómez","document_type":"cedula","document_number":"40212345678",
 "position_title":"Tecnico","department":"Operativa","hire_date":"2023-10-10","status":"active",
 "termination_date":null,"sicf_employee_id":null,"updated_at":"2026-11-22T10:00:00-04:00"}]}
```

### `GET /employees/by-document/{cedula}`
Acepta la cédula con o sin guiones. `404` si no existe.

### `PUT /employees/{id}/sicf-link`
Cuerpo: `{"sicf_employee_id": 57}` para enlazar, `{"sicf_employee_id": null}` para desenlazar.
`409` si ese id del SICF ya está enlazado con otra ficha. Queda en la auditoría del portal como «API sicf-rd».

### `GET /ping`
Prueba de conexión. En el servidor: `sudo -u portalkn php /var/www/portal-kn/artisan portalkn:api-selftest`.

## Flujo propuesto en el SICF (cambio del SICF, con su propia aprobación)
1. Al registrar o editar un empleado en nómina, el SICF consulta `by-document/{cédula}`.
2. Si existe y no está enlazado, llama `sicf-link` con su id.
3. Una vez al día reconcilia con `GET /employees?updated_since=…` para enterarse de cambios de estado
   (p. ej. un empleado desvinculado en el portal → revisar su baja en nómina). El SICF decide; el portal no toca la nómina.

---

# Contrato v2 (2.6.0, 22/11/2026) · Volantes de pago y permisos/vacaciones

**Decisiones del 22/11/2026:** los volantes se consultan **en vivo** en el SICF (el portal no guarda copia);
los permisos y vacaciones se aprueban en el portal (un nivel: encargado, gerente o superusuario) y el SICF
los lee para la nómina. El saldo de vacaciones lo calcula el portal por la fecha de ingreso.

## A. Lo que el portal ya ofrece al SICF (listo en 2.6.0)

### `GET /leave-requests`  (firmado, cliente `sicf-rd`)
Parámetros opcionales: `status` (por defecto `approved`; también `pending`, `rejected`, `cancelled`),
`type` (`vacaciones`, `permiso_personal`, `licencia_medica`, `otro`), `updated_since`, `from`, `to` (fechas ISO).
```json
{"success":true,"count":1,"data":[{"id":12,"employee_id":5,"sicf_employee_id":57,"document_number":"40212345678",
 "type":"vacaciones","type_label":"Vacaciones","start_date":"2026-12-07","end_date":"2026-12-12","days":6,
 "status":"approved","decided_at":"2026-11-23T10:15:00-04:00","updated_at":"2026-11-23T10:15:00-04:00"}]}
```
No incluye el motivo escrito por el empleado (puede ser personal). `days` son días laborables (lunes a sábado);
el aprobador pudo reducirlos por feriados.

## B. Lo que el SICF debe publicar para el portal (cambio del SICF, con su propia aprobación)

El portal llama al SICF firmando con `SICF_API_SECRET` (cabecera `X-KN-Client: portal-kn`), misma firma que arriba.
La URL base va en `SICF_API_URL` del `.env` del portal (p. ej. `http://127.0.0.1` con el `Host` del SICF).
El `employee_id` es el **id del empleado en el SICF** (`sicf_employee_id` de la ficha del portal); el portal
lo toma de la ficha de quien consulta, nunca de lo que envía el teléfono.

### `GET /api/portal/v1/payslips?employee_id={id}`
Solo nóminas **cerradas/pagadas** de ese empleado, más recientes primero.
```json
{"success":true,"data":[{"id":9,"period":"1ra quincena noviembre 2026","period_start":"2026-11-01",
 "period_end":"2026-11-15","pay_date":"2026-11-15","gross":15000.00,"deductions":1200.50,"net":13799.50,"currency":"DOP"}]}
```

### `GET /api/portal/v1/payslips/{id}?employee_id={id}`
`404 {"success":false,"message":"…"}` si el volante no es de ese empleado o no existe.
```json
{"success":true,"data":{"id":9,"period":"1ra quincena noviembre 2026","period_start":"2026-11-01","period_end":"2026-11-15",
 "pay_date":"2026-11-15","gross":15000.00,"deductions":1200.50,"net":13799.50,"currency":"DOP",
 "earnings":[{"concept":"Salario quincenal","amount":15000.00}],
 "deductions_detail":[{"concept":"SFS (3.04 %)","amount":456.00},{"concept":"AFP (2.87 %)","amount":430.50},{"concept":"ISR","amount":314.00}],
 "notes":null}}
```
Mientras el SICF no publique estas rutas, el portal y la app muestran «La nómina todavía no publica volantes
para el portal» (o «aún no está conectada» si falta `SICF_API_URL`/`SICF_API_SECRET`). Nada más se afecta.

## C. Activación (portal 2.6.1 + rama del SICF `feature/api-portal-volantes`, PR #30)
Después de integrar la rama en el SICF, en el servidor (la clave se copia sin mostrarse):
```
S=$(sudo grep '^SICF_API_SECRET=' /var/www/portal-kn/.env | cut -d= -f2-)
sudo sed -i '/^SICFRD_PORTAL_SECRET=/d' /var/www/sicf-rd/.env
echo "SICFRD_PORTAL_SECRET=$S" | sudo tee -a /var/www/sicf-rd/.env >/dev/null; unset S
sudo sed -i 's#^SICF_API_URL=.*#SICF_API_URL=http://127.0.0.1#' /var/www/portal-kn/.env
cd /var/www/sicf-rd && sudo -u www-data php artisan config:cache
sudo -u portalkn php /var/www/portal-kn/artisan config:cache
sudo -u portalkn php /var/www/portal-kn/artisan portalkn:sicf-test
```
`portalkn:sicf-test` debe decir «Conexión con el SICF: correcta». Si no, explica la causa (clave, URL o rama).
El SICF solo acepta estas llamadas desde la misma máquina (127.0.0.1) y nunca por el túnel de Cloudflare.

## D. Gastos de flotilla (portal 2.9.0)
`GET /fleet-expenses` (firmado, cliente `sicf-rd`): gastos **aprobados** aún sin referencia del SICF
(`pending_only=0` para ver todos; `updated_since` opcional).
```json
{"success":true,"count":1,"data":[{"key":"combustible-12","type":"combustible","id":12,"date":"2026-11-23",
 "amount":"450.00","currency":"DOP","payment":"efectivo","description":"Combustible K012345 · 1.5 gal · 10,120 km · Shell Andrés",
 "vehicle":{"code":"V-001","plate":"K012345"},"employee":{"sicf_employee_id":57,"document_number":"40212345678","name":"…"},
 "approved_at":"2026-11-23T10:00:00-04:00","sicf_reference":null}]}
```
`type`: `combustible` | `mantenimiento`. `payment`: `efectivo` | `caja_chica` | `transferencia` | `credito`.
Al contabilizar: `PUT /fleet-expenses/{type}/{id}/sicf` con `{"reference":"AS-2026-0457"}` → ya no vuelve a salir
(409 si ya tenía otra referencia). El lado del SICF (leer, contabilizar en gasto de combustible/mantenimiento contra
caja/caja chica/banco y devolver la referencia) es una rama aparte con su propia aprobación.
