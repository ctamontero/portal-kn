# Portal KN 2.11.0 · Fases 8, 9 y 10 (y correcciones)

## Correcciones
- **Mapa FTTH sin mosaicos «Access blocked»**: OpenStreetMap rechazaba las peticiones del portal. Ahora el fondo es de Esri
  (calles y satélite con nombres); OpenStreetMap queda como tercera opción en el botón de capas.
- **Teléfono del cliente**: muchos tickets de DomISP llegan sin teléfono. Al marcar «En camino» el portal lo busca una vez
  (primero en el ticket, luego en el servicio del NIC y en la ficha del cliente en DomISP) y lo guarda. El técnico lo ve
  desde «En camino» con los botones de llamar y WhatsApp; si DomISP no lo tiene, sale «no registrado».
- **Volantes «Su ficha aún no está enlazada»**: el portal enlaza cada ficha con el SICF por la cédula. Necesita la rama
  del SICF **feature/api-portal-empleados** (solicitud #32). Después: Personal → Empleados → «Enlazar con el SICF».
  También se intenta solo cada día a las 6:10 y cuando el empleado abre sus volantes.

## Fase 8 · Biblioteca y WhatsApp
**Mi cuenta → Biblioteca** (todos): reglamentos, políticas, procedimientos y formularios. Cada quien ve lo que le toca.
- La gestión (Gerente, Encargado/a) publica, sube versiones nuevas, archiva y decide si va a todos o a ciertos roles.
- Con «Pedir constancia», cada usuario marca **«Leí y acepto»** (portal o app); cada versión nueva se acepta otra vez.
  En el documento, la gestión ve quién falta.

**WhatsApp a clientes** (oficina): en cada orden y en cada solicitud del sitio hay una tarjeta «WhatsApp al cliente»:
- **Abrir WhatsApp**: abre WhatsApp en la computadora o el teléfono con el mensaje listo. No requiere configurar nada.
- **Enviar por la API** (opcional): Administración → WhatsApp con el Phone Number ID y el token de la Cloud API de Meta.
  Para escribir primero al cliente, Meta exige plantillas aprobadas: ponga su nombre en la plantilla del portal.
- **Aviso automático «Técnico en camino»** al cliente cuando el técnico marca En camino (solo con la API y la plantilla aprobada).
- Plantillas editables con {cliente}, {tecnico}, {orden}, {nic}, {empresa}, {telefono}, {fecha}; todo queda en la bitácora.

## Fase 9 · Migración del portal anterior
Administración → **Migración** (superusuario). Toma los datos de la copia del portal anterior que ya está en el servidor:
- **Mapa FTTH**: las rutas de fibra, las terminales SLA (como NAP), las mangas/mufas y las zonas, en capas por archivo
  (PON 01 … PON 16, Zonas). Las NAP llegan sin puertos: en Mapa FTTH → Importar y ajustes → «Asignar» puertos de una vez.
- **Vehículos**: los 3 vehículos con su código, placa, último técnico asignado y la carga de combustible (marcada como
  ya contabilizada, para que no vuelva a pasar al SICF).
- **Documentos**: la lista de la biblioteca. Los PDF están en HostGator: quedan como «Falta el archivo» hasta subirlos.
- El instalador lo hace **solo la primera vez**; luego se puede repetir desde la pantalla. «Probar» muestra qué haría sin cambiar nada.
- Para traer datos más recientes del portal anterior: `sudo bash deploy/install.sh --import-legacy ~/respaldo_nuevo.sql.gz`.

## Fase 10 · Sitio público
Administración → **Sitio público** (Gerente): nombre, frase, presentación, servicios, teléfonos, WhatsApp, horario y planes.
Mientras esté apagado, solo lo ve quien lo administra (con un aviso de «Vista previa»).
- Dirección: **/portal/sitio** (por ejemplo, http://192.168.25.247/portal/sitio).
- Planes, consulta de **cobertura** tocando el mapa o con la ubicación del teléfono (responde «hay servicio», «zona de servicio»,
  «red cerca» o «aún no llegamos», sin mostrar NAP ni rutas), formulario de **solicitud** y botón de WhatsApp.
- Las solicitudes llegan a **Operación → Solicitudes del sitio** (Gerente, Encargado/a, Secretaría, Asistente) con su
  cobertura, y se contestan por WhatsApp desde ahí. Hay aviso push a la oficina.

## Instalar
1. SICF: aprobar e integrar la solicitud #32: `cd /var/www/sicf-rd && bash deploy/local/integrar_rama.sh feature/api-portal-empleados`
2. Portal:
```
scp C:\portal\portal-kn-2.11.2.zip deploy@100.111.165.36:~/
cd ~ && rm -rf portal-kn-2.11.2 && unzip -q portal-kn-2.11.2.zip && cd portal-kn-2.11.2
sudo bash deploy/install.sh --update
```
Debe terminar con «Tests: 142 passed» (141 y 1 omitida sin php-zip) y «SICF intacto». Verá el paso
«Mapa FTTH, vehículos y documentos del portal anterior».
3. App: APK 1.4.0 (GitHub → Actions → compilación #14 → artefacto «kamsys-tecnicos»).
