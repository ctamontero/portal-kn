# Portal KN 2.0 · Fase 1 — Acceso, usuarios, roles y auditoría

Versión 2.0.0-fase1 · Soluciones Liven, S.R.L. (Kamsys Network)

## Qué incluye
- Inicio de sesión con usuario o correo, bloqueo temporal tras 5 intentos fallidos y bitácora de accesos.
- Las contraseñas del portal anterior siguen funcionando (se convierten al formato nuevo al primer acceso).
- Usuarios: alta con contraseña temporal, edición, activar/desactivar (cierra sus sesiones), restablecer contraseña.
- Roles de puesto (Superusuario, Gerente, Encargado/a, Secretaría, Asistente, Técnico) y **excepciones por persona** (permitir/denegar; denegar siempre gana).
- Delegación segura: nadie puede dar un rol o permiso que no tiene; solo un superusuario toca a otro superusuario; siempre queda al menos un superusuario activo.
- Auditoría de cambios que no se puede editar ni borrar (bloqueada en el código y en la base de datos).
- API firmada (HMAC) para conectarse con el SICF-RD: `/portal/api/v1/ping`.
- Importación de los usuarios del portal de HostGator, con sus roles de puesto.

## Cómo convive con el SICF-RD
| | SICF-RD | Portal KN |
|---|---|---|
| Carpeta | /var/www/sicf-rd | /var/www/portal-kn |
| Dirección | http://192.168.25.247/ | http://192.168.25.247/portal |
| Base de datos | la suya | portal_kn (+ portal_kn_testing, portalkn_legacy) |
| Usuario de BD | el suyo | portal_kn, solo con permisos sobre sus 3 bases |
| PHP-FPM | su pool | pool propio `portal-kn`, usuario `portalkn` |
| Cookie de sesión | la suya | `portalkn_session`, limitada a /portal |

Lo único que se toca del SICF es **una línea** `include` en su sitio de Nginx. El instalador la respalda,
valida con `nginx -t`, recarga en caliente y comprueba que el SICF responda igual que antes; si no, la revierte solo.

## Instalación (paso a paso)
1. Desde su PC, copie al servidor el paquete y el respaldo del portal viejo:
   ```
   scp portal-kn-fase1.zip soluc751_portal_sql.gz USUARIO@192.168.25.247:~/
   ```
2. Entre al servidor y descomprima:
   ```
   ssh USUARIO@192.168.25.247
   cd ~ && rm -rf portal-kn-fase1 && unzip -q portal-kn-fase1.zip && cd portal-kn-fase1
   ```
3. Diagnóstico (no cambia nada):
   ```
   sudo bash deploy/install.sh --check
   ```
   Si aparecen restos del intento anterior (`portalkn`), agregue `--clean-old` en el paso 4 (los respalda en /var/backups/portal-kn).
4. Instalación:
   ```
   sudo bash deploy/install.sh --install --legacy-dump ~/soluc751_portal_sql.gz
   ```
   El instalador corre las pruebas automáticas **antes** de publicar. Si alguna falla, se detiene sin tocar Nginx.
   Si al final no hay un superusuario activo, le pedirá el usuario a promover.
5. Abra http://192.168.25.247/portal y entre con su usuario y contraseña del portal anterior.

## Otras órdenes
```
sudo bash deploy/install.sh --update                     # nueva versión del código (respalda la BD antes)
sudo bash deploy/install.sh --import-legacy archivo.gz   # reimportar usuarios del portal viejo
sudo bash deploy/install.sh --uninstall                  # retira /portal, pool y cron; conserva datos
sudo -u portalkn php /var/www/portal-kn/artisan portalkn:make-user USUARIO "Nombre" --role=tecnico
```

## Respaldos
Diario a las 2:35 a. m. en `/var/backups/portal-kn/daily` (14 días): base `portal_kn` y copia del `.env`.

## Para validar la fase (marque cada punto)
- [ ] `--check` sin errores y el SICF sigue funcionando igual después de instalar.
- [ ] Entro con mi usuario y contraseña del portal anterior.
- [ ] Veo en **Usuarios** a las personas del portal anterior con su rol de puesto.
- [ ] Creo un usuario de prueba, me da una contraseña temporal y al entrar me obliga a cambiarla.
- [ ] Le doy a alguien una excepción (p. ej. *Ver auditoría*) y aparece como permiso efectivo.
- [ ] Desactivo al usuario de prueba y ya no puede entrar.
- [ ] En **Auditoría** aparecen todos esos cambios con su motivo.
- [ ] En **Accesos** aparecen mis entradas y los intentos fallidos.

Si todo está bien, responda **APROBAR FASE 1**. Con eso arranca la Fase 2 (empleados y enlace con el SICF).
