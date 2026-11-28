# Portal KN 2.7.2 · Fase 5 — Asistencia y desempeño

App de técnicos: **Kamsys Técnicos 1.2.0**.

## Decisiones (22/11/2026)
- Marcaje en la **app** (técnicos) y en el **portal** (oficina), con GPS; además **importación del reloj biométrico**.
- **Todos marcan solo en la oficina.** Nada se descuenta: se **registra y se reporta**.
- **KPI visibles al técnico** en Mi ficha → Métricas y Bonificaciones, **solo porcentajes** (nunca montos).

## Qué incluye
**Para cada empleado**
- App → pestaña **Asistencia**: botón grande «Marcar entrada / Marcar salida» (el servidor decide cuál), foto opcional,
  lo marcado hoy y el mes (asistencia %, puntualidad %, días). Web → Mi cuenta → **Mi asistencia**.
- Reglas: hora del servidor; GPS real dentro del radio de la oficina, con precisión suficiente; se rechaza la
  **ubicación simulada** del teléfono; no se marca dos veces en un minuto. En el portal web también se acepta
  desde una **red de la oficina** (las computadoras de la oficina no necesitan GPS).
- **Métricas y Bonificaciones**: Órdenes a tiempo (SLA) %, Asistencia %, Puntualidad % del mes.

**Oficina** (Personal)
- **Asistencia** (`attendance.view`: Gerente, Encargado/a, Secretaría): hoy (presentes, tarde, ausentes, sin marcar),
  el mes por empleado (con CSV) y el detalle de cada empleado con sus marcajes y su ubicación.
- **Configuración y reloj** (`attendance.manage`: Gerente, Encargado/a):
  - Ubicación de la oficina («Usar mi ubicación actual» desde el teléfono estando en la oficina), radio (100 m),
    precisión GPS máxima (100 m), tolerancia de tardanza (10 min) y **redes de la oficina**.
  - Horarios (por omisión «General»: lun–vie 8:00–17:00, sáb 8:00–12:00 — ajústelo) y horario por empleado.
  - Feriados. **Código del reloj** de cada empleado.
  - **Importar el reloj**: archivo *attlog* de ZKTeco o CSV/TXT con «código, fecha y hora»; las repetidas se ignoran
    y los códigos sin empleado se informan.
  - **Marcaje manual** (olvidos, fallas) con motivo, y **anular** marcajes con motivo. Nadie se registra a sí mismo.
    Los marcajes nunca se borran. Todo queda auditado.
- **Desempeño** (`performance.view`: Gerente, Encargado/a): por empleado y mes — órdenes completadas, % a tiempo (SLA),
  tiempo promedio de respuesta (asignada → En trabajo) y de resolución (En trabajo → completada), vencidas abiertas,
  % asistencia y % puntualidad.

**Cálculo del día**: Presente · Tarde (entrada después del horario + tolerancia) · Ausente · Sin salida · Permiso
(permiso o vacaciones aprobados) · Feriado · Libre. Con el reloj, la primera marca del día es la entrada y la última la salida.
Horas extra = salida después del horario (solo se reportan).

## Instalar
```
scp C:\portal\portal-kn-2.7.2.zip deploy@100.111.165.36:~/
```
```
cd ~ && rm -rf portal-kn-2.7.2 && unzip -q portal-kn-2.7.2.zip && cd portal-kn-2.7.2
sudo bash deploy/install.sh --update
```
Debe terminar con «Tests: 109 passed» y «SICF intacto». Luego la APK 1.2.0 en los teléfonos.

## Para validar la fase 5
- [ ] Personal → Asistencia → Configuración: ubicación de la oficina (desde el teléfono, en la oficina), redes de la oficina, horario.
- [ ] Un técnico marca entrada en la app dentro de la oficina (y no puede hacerlo afuera).
- [ ] Una persona de oficina marca en el portal desde una computadora de la oficina.
- [ ] Códigos del reloj e importación de un archivo del reloj.
- [ ] Hoy / Mes / CSV; marcaje manual y anulación con motivo.
- [ ] Desempeño (oficina) y Métricas y Bonificaciones (técnico) con porcentajes.
