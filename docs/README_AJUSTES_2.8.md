# Portal KN 2.8.1 · Ajustes (22/11/2026)

Solo servidor. Los cambios de la app quedan acumulados para la APK final (lista en el repositorio de la app,
`PENDIENTES_APK.md`); el servidor ya los soporta.

1. **Vacaciones con solo la fecha inicial.** Los días salen solos del saldo del año de servicio
   (14 días tras 1 año, 18 desde los 5), contando los días con horario del empleado y saltando los feriados.
   La gerencia (permiso nuevo `leave.edit`: Gerente y Superusuario) puede **cambiar las fechas** de solicitudes
   pendientes o aprobadas (Personal → Permisos y vacaciones → «Cambiar fechas»), además de aprobar o rechazar.
   El Encargado/a sigue pudiendo aprobar o rechazar (decisión de la Fase 4B), pero no cambia fechas.
   Los otros permisos (personal, licencia, otro) siguen con fecha inicial y final.
2. **Órdenes cerradas bloqueadas para el técnico.** Solo ve cliente, NIC, zona, plan, el trabajo (con lo que se hizo)
   y la historia; sin dirección, teléfono, mapas ni evidencias. **Desde la medianoche** del día del cierre ya no aparecen.
3. **Superusuarios en la app** (servidor listo): entran aunque no tengan ficha, ven todas las órdenes y pueden
   asignar, anotar, completar, posponer, reanudar y cancelar.
5. **Usuario sin espacios:** el portal y la app ignoran los espacios que el teclado agrega en el usuario; el campo
   web ya no pone mayúsculas ni autocorrige.
7. **Teléfono del cliente** con botones **📞 Llamar** y **💬 WhatsApp** (números 809/829/849 con +1).

Pendientes solo de la app (APK final): 4 logo en la portada, 6 mover «dirección del servidor» al interior para
superusuarios, y las pantallas de 1, 2, 3, 5 y 7.

## Instalar
```
scp C:\portal\portal-kn-2.8.1.zip deploy@100.111.165.36:~/
```
```
cd ~ && rm -rf portal-kn-2.8.1 && unzip -q portal-kn-2.8.1.zip && cd portal-kn-2.8.1
sudo bash deploy/install.sh --update
```
Debe terminar con «Tests: 112 passed» y «SICF intacto».
