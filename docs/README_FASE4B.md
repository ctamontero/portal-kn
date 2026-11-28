# Portal KN 2.6.2 · Fase 4B — Mi cuenta (autoservicio del empleado)

Para todo el personal (web) y para los técnicos en la app **Kamsys Técnicos 1.1.1**.

## Qué incluye
**Mi cuenta** (menú web y pestaña de la app)
- **Mi ficha**, con la sección **Métricas y Bonificaciones** (por ahora solo el aviso de desarrollo futuro:
  metas, evaluaciones, KPI y SLA con su % de cumplimiento; el técnico verá solo porcentajes, nunca montos,
  y los montos pasarán a la nómina del SICF como «Pago de bonificaciones»).
- **Cambiar contraseña** (en la app, al cambiarla se desconectan sus otros teléfonos).
- **Volantes de pago**: se consultan en vivo en la nómina del SICF; cada quien ve solo los suyos.
  Necesita el cambio del SICF descrito en `INTEGRACION_SICF.md` (contrato v2, parte B). Hasta entonces se ve un aviso.
- **Permisos y vacaciones**: saldo del año de servicio (14 días tras 1 año, 18 desde los 5 años — art. 177 del
  Código de Trabajo, a validar con el contador), solicitar (vacaciones, permiso personal, licencia médica, otro),
  ver la respuesta y cancelar mientras esté pendiente. Se cuentan días laborables de lunes a sábado.
- **Reportar incidente**: avería, accidente, situación personal o reporte general, con fotos, videos y documentos
  (fotos y documentos hasta 20 MB, videos hasta 100 MB, máximo 10 por envío), ubicación GPS si el teléfono la da,
  comentarios y archivos después. La historia y los archivos no se pueden borrar ni cambiar (SHA-256).

**Oficina**
- **Personal → Permisos y vacaciones** (permiso `leave.approve`: Gerente, Encargado/a, Superusuario):
  aprobar (puede reducir días por feriados) o rechazar con motivo. Nadie decide su propia solicitud. Aviso al empleado.
- **Operación → Incidentes**: por tipo.
  - Averías y generales: `incidents.view` (Secretaría, Asistente, Encargado/a, Gerente, Superusuario).
  - Accidentes y situaciones personales: `incidents.view_sensitive` (Gerente, Superusuario).
  - Accidente: aviso inmediato al teléfono de quienes tienen `incidents.view_sensitive`.
  - Estados: Abierto → En revisión → Cerrado (cerrar exige escribir qué se hizo). Aviso al que reportó.
- **API para el SICF**: `GET /portal/api/v1/leave-requests` (aprobadas, firmada).

**Servidor**
- Subidas hasta 100 MB por archivo: el instalador ajusta el pool PHP del portal y su bloque de Nginx (`/portal`),
  con respaldo y vuelta atrás automática; comprueba que el SICF siga respondiendo igual. El pool y el sitio del SICF no se tocan.
- El respaldo diario incluye los archivos de incidentes (`incidentes-AAAAMMDD.tar.gz`, 14 días).
- 102 pruebas automáticas.

## Instalar
```
scp C:\portal\portal-kn-2.6.2.zip deploy@100.111.165.36:~/
```
En el servidor:
```
cd ~ && rm -rf portal-kn-2.6.2 && unzip -q portal-kn-2.6.2.zip && cd portal-kn-2.6.2
sudo bash deploy/install.sh --update
```

## Para validar la fase 4B
- [ ] La actualización termina con «Tests: 102 passed» y «SICF intacto».
- [ ] Un técnico (web o app 1.1.1) ve Mi cuenta: ficha, contraseña, volantes (aviso), permisos, incidentes.
- [ ] Solicitud de vacaciones → aparece en Personal → Permisos y vacaciones → aprobar → el técnico recibe aviso.
- [ ] Reporte de avería con foto, video corto y PDF → la secretaría lo ve; un reporte «personal» no lo ve.
- [ ] Reporte de accidente → llega el aviso al teléfono de la gerencia (si tiene la app con sesión).
