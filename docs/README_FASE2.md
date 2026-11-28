# Portal KN 2.1.1 · Fase 2 — Empleados y enlace con el SICF

## Qué incluye
- **Empleados** (menú Personal): ficha operativa con puesto, área, ingreso, estado laboral, contacto y usuario del portal.
  Pestañas por estado, búsqueda por nombre, código, puesto, área o cédula.
- **Datos personales protegidos:** la cédula, el teléfono, el correo y la dirección solo los ve y edita quien tiene
  el permiso «Ver y editar datos personales».
- **Estado laboral:** activo, suspendido, inactivo, desvinculado (con fecha de salida y motivo). Al inactivar o desvincular
  se desactiva su usuario del portal y se cierran sus sesiones.
- **Mi ficha:** cada persona ve su propia ficha.
- **Fichas del portal anterior** importadas y enlazadas con los usuarios de la Fase 1. No se importan salarios, bancos ni nómina.
- **API para el SICF** (firmada): consultar empleados por cédula y guardar el enlace. Contrato en `INTEGRACION_SICF.md`.
- **Permisos nuevos:** `employees.view` (Gerente, Encargado/a), `employees.manage` y `employees.view_personal` (Gerente).
  Al actualizar, solo se agregan los permisos nuevos a los roles existentes; no se devuelve nada que usted haya quitado.

## Actualizar
Desde su PC:
```
scp "$HOME\Downloads\portal-kn-2.1.1.zip" deploy@192.168.25.247:~/
```
En el servidor:
```
cd ~ && rm -rf portal-kn-2.1.1 && unzip -q portal-kn-2.1.1.zip && cd portal-kn-2.1.1
sudo bash deploy/install.sh --update
```
Respalda la base, migra, corre las 57 pruebas, importa las fichas del portal anterior y verifica la API firmada.
El portal queda en mantenimiento unos segundos; el SICF no se toca.

## Para validar la fase
- [ ] Menú **Personal → Empleados**: aparecen las 9 fichas del portal anterior con su puesto y estado.
- [ ] Cada ficha muestra su usuario del portal (los 8 migrados quedan enlazados).
- [ ] Registro un empleado de prueba con una cédula de 11 dígitos (p. ej. `001-0000000-1`) y se muestra con guiones.
- [ ] Una cédula repetida o incompleta es rechazada.
- [ ] Desvinculo al empleado de prueba con motivo: su usuario queda inactivo y todo aparece en **Auditoría**.
- [ ] **Mi ficha** muestra mis datos.
- [ ] Con un usuario Encargado/a no se ven cédulas ni teléfonos.
- [ ] La verificación final del instalador dice «API firmada para el SICF responde».

Si todo está bien, responda **APROBAR FASE 2**.
