# Portal KN 2.10.0 · Fase 7 — Mapa FTTH

## Qué incluye
**Operación → Mapa FTTH** (`ftth.view`: Gerente, Encargado/a, Secretaría, Asistente)
- Mapa de la red con **calles o satélite**. El mapa (Leaflet) se sirve desde el propio portal; solo las imágenes
  del fondo vienen de internet (OpenStreetMap y Esri).
- **Capas** (un archivo o grupo de Google Earth) y **tipos**: OLT, caja NAP, mufa/empalme, splitter, poste,
  ruta de fibra y zona de cobertura. Se encienden y apagan a la derecha.
- Las **NAP** se pintan según sus puertos: verde (libres), amarillo (2 o menos), rojo (llena), gris (sin puertos registrados).
- **Factibilidad**: escriba un NIC o pegue coordenadas como las copia Google Maps (`18.45, -69.68`), o use
  «Consultar punto» y toque el mapa. Responde:
  - **Hay servicio**: una NAP en servicio, con puertos libres, alcanza el punto (alcance de la NAP, por defecto 250 m).
  - **En zona de cobertura**: dentro de una zona, pero ninguna NAP libre lo alcanza.
  - **Red cercana**: hay NAP a menos de 500 m, pero fuera de alcance o llenas.
  - **Sin red cerca**.
- **Elementos** (lista con filtros por tipo, capa, estado, NAP llenas o con pocos puertos, y búsqueda por NIC o cliente).

**Administrar** (`ftth.manage`: Gerente, Encargado/a)
- Agregar un punto tocando el mapa («+ Punto»), dibujar rutas («+ Ruta») y zonas («+ Zona»); editar y quitar.
- **Puertos de cada NAP**: conectar un cliente (NIC) a un puerto, liberar con motivo e historial.
  Si el cliente ya estaba en otro puerto, ese se libera solo. Los **puertos de reserva** solo los usa la oficina.

**Importar y ajustes** (`ftth.import`: Gerente)
- Importar **KML o KMZ** de Google Earth. Primero hay una **vista previa por carpeta** para elegir qué es cada grupo
  (el portal lo propone por el nombre: «NAP», «CTO», «caja», «OLT», «mufa», «poste»…; líneas = rutas, polígonos = zonas).
- Los puertos y el splitter se toman del nombre o la descripción («16 puertos», «1x16»).
- **Reimportar no duplica**; si una NAP/OLT/mufa se movió en Google Earth, se actualiza por su nombre.
- Capas (nombre, color, visible; quitar con o sin sus elementos), centro y zoom del mapa, alcance de una NAP y radio de «red cercana».

**Órdenes de trabajo**: tarjeta **Red FTTH** con la NAP y el puerto del cliente y las NAP cercanas (con «Cómo llegar»).
El técnico la ve desde «En camino» y **registra la NAP y el puerto** con la orden «En trabajo» (no puede usar los de reserva).
La oficina puede registrarla o liberarla en cualquier momento.

**App** (APK 1.3.0): en la orden, «Red FTTH» con las NAP cercanas y el registro de NAP/puerto; para superusuarios,
Factibilidad con el GPS del teléfono. API: `GET/POST /orders/{id}/ftth`, `GET /ftth/feasibility?lat=&lng=`, `me.ftth`.

## Instalar
```
scp C:\portal\portal-kn-2.10.0.zip deploy@100.111.165.36:~/
```
```
cd ~ && rm -rf portal-kn-2.10.0 && unzip -q portal-kn-2.10.0.zip && cd portal-kn-2.10.0
sudo bash deploy/install.sh --update
```
Debe terminar con «Tests: 123 passed» (o 122 y 1 omitida si falta php-zip) y «SICF intacto».
Para abrir KMZ el servidor necesita php-zip (el diagnóstico avisa); si falta: `sudo apt install php8.5-zip`.
Sin él, en Google Earth use «Guardar lugar como… → KML».

## Para validar la fase 7
- [ ] Ajustes: centro del mapa en la zona de servicio.
- [ ] Importar el KMZ/KML de la red (el que usaba el portal anterior o el de Google Earth) y revisar la vista previa.
- [ ] Completar los puertos de algunas NAP y conectar clientes de prueba.
- [ ] Factibilidad por NIC, por coordenadas y tocando el mapa.
- [ ] En una instalación, el técnico registra NAP y puerto desde la app.
