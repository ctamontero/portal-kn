# Portal KN 2.4.1 · Fase 3 — Órdenes de trabajo con DomISP

## Qué incluye
- **Órdenes de trabajo** (menú Operación): cada ticket de DomISP entra como orden `OT-000123` con cliente, NIC,
  teléfono, dirección, zona, plan, coordenadas (botón al mapa) y descripción.
- **Importación automática cada 5 minutos** y botón «Sincronizar con DomISP». Tickets que llegan ya cerrados no se importan;
  si un ticket se cierra directamente en DomISP, la orden se completa sola.
- **Etapas:** Pendiente → Asignada → En camino → En trabajo → Completada, más Pospuesta (con fecha y motivo) y Cancelada.
- **Plazos:** soporte 24 h, instalación 48 h (desde que se abrió en DomISP), ajustables. Las vencidas se marcan en rojo.
- **Tablero de oficina** por estado, técnico y tipo, con la pestaña **En ejecución** (asignadas, en camino o en trabajo, vencidas o no); **Mis órdenes** para cada técnico (solo ve las suyas).
- **Secuencia del técnico, un paso a la vez** (no puede saltar ninguno):
  1. Marcar «En camino» · 2. Marcar «En trabajo» · 3. Subir evidencias · 4. Qué se hizo · 5. Completar orden.
  Si pospone, la orden queda en el paso donde iba y él mismo la reanuda ahí.
- **Aviso a los 5 minutos:** si el técnico no marca el siguiente paso, la pantalla muestra una ventana (y vibra) pidiéndole que lo marque.
- **Evidencias:** solo fotos, tomadas con la cámara del teléfono, varias por orden; se reducen en el teléfono antes de subir.
- **El técnico no ve facturación** (deuda, saldo, precios): solo datos técnicos y del equipo. Tampoco escribe notas: solo ve la historia.
- **Información por etapas:** al asignarse, el técnico ve solo nombre del cliente, NIC y el trabajo. Al marcar «En camino»
  aparecen teléfono, dirección, «Cómo llegar», «Ver en Google Maps» y «Ver datos técnicos del servicio».
- **GPS de cada paso:** cada vez que el técnico marca un paso, el teléfono envía su ubicación; queda en la historia de la orden
  (enlace 📍) y en su perfil. El técnico no la ve; sí la oficina, gerencia y superusuarios (permiso `locations.view`).
- **Ubicación periódica del técnico:** cada 5 minutos, de lunes a sábado de 8:00 a 20:00, mientras el portal esté abierto en su
  teléfono. Se ve en Personal → Empleados → (técnico) → «Ubicación periódica del técnico» (últimos 7 días; se guardan 90).
- **Requisito para el GPS:** los teléfonos solo entregan la ubicación en páginas **https**. Se usa el acceso por Tailscale:
  `https://<servidor>.<tailnet>.ts.net/portal` (el portal ya genera los enlaces en https cuando se entra por ahí).
- **Notas** (solo oficina) e **historia** de cada orden que no se puede borrar.
- **Cierre en DomISP:** al completar una orden de soporte, el portal cierra el ticket con la nota del técnico.
  Si falla (o falta enlazar al técnico), la orden queda completada en el portal y el cierre se reintenta solo.
- **Consulta en DomISP** del servicio y la deuda del cliente desde la orden.
- **Integración DomISP** (solo superusuario): URL, API Key cifrada, tipos de orden, plazos y enlace del personal.
- **Permisos nuevos:** `orders.view`, `orders.manage` (Gerente, Encargado/a, Secretaría), `orders.view` (Asistente),
  `orders.own` (Técnico y Gerente).

## Instalar (después del 5/12, fuera de la ventana sin cambios)
Desde su PC:
```
scp "$HOME\Downloads\portal-kn-2.4.1.zip" deploy@192.168.25.247:~/
```
En el servidor:
```
cd ~ && rm -rf portal-kn-2.4.1 && unzip -q portal-kn-2.4.1.zip && cd portal-kn-2.4.1
sudo bash deploy/install.sh --update
```

## Poner en marcha
1. **Administración → Integración DomISP:** pegue la URL de la API (https://…/api.php) y la API Key, marque «Conexión activa» y guarde.
2. **Probar conexión:** muestra cuánto personal y cuántos tickets de muestra trae de cada tipo.
   Si «Instalación de cliente» da error, DomISP no ofrece ese tipo por la API: deje vacío su «Tipo en DomISP».
3. **Cargar personal de DomISP** y enlace cada técnico con su usuario de DomISP (hace falta para cerrar tickets).
4. Revise que cada técnico tenga su usuario del portal enlazado a su ficha (Personal → Empleados).
5. **Sincronizar ahora** y asigne las órdenes pendientes.

## Para validar la fase
- [ ] La prueba de conexión responde y aparecen tickets reales de DomISP como órdenes.
- [ ] Asigno una orden a un técnico; él la ve en **Mis órdenes** y no ve las de otros.
- [ ] El técnico ve un solo paso a la vez y no puede saltarse ninguno.
- [ ] Las fotos se toman con la cámara; se pueden tomar varias.
- [ ] Si deja pasar 5 minutos sin marcar el siguiente paso, aparece el aviso.
- [ ] Si pospone, al reanudar sigue en el mismo paso.
- [ ] El técnico no ve deuda ni saldo del cliente, ni puede escribir notas.
- [ ] «Cómo llegar» abre Google Maps en el teléfono, y solo aparece después de «En camino».
- [ ] Al marcar un paso desde el teléfono (por https), la historia muestra 📍 a la oficina y no al técnico.
- [ ] En la ficha del técnico aparece su ubicación periódica en horario laboral.
- [ ] El ticket queda cerrado en DomISP con esa nota.
- [ ] Una orden pospuesta no aparece como vencida y la oficina la puede reactivar.
- [ ] Un ticket cerrado directamente en DomISP aparece completado en el portal tras la siguiente sincronización.

Si todo está bien, responda **APROBAR FASE 3**.
