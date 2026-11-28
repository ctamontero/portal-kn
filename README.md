# Portal KN 2.0 · Soluciones Liven (Kamsys Network)

Portal interno (Laravel 13) instalado en SICF-STG junto al SICF-RD, en `/var/www/portal-kn` (`/portal`).

| Carpeta | Contenido |
|---|---|
| `src/` | Código del portal (se copia sobre el esqueleto de Laravel 13) |
| `deploy/install.sh` | Instalador y actualizador (respaldo, migraciones, pruebas, Nginx sin tocar el SICF) |
| `deploy/portalkn.sh` | Comando `portalkn` del servidor |
| `docs/` | Cambios, pendientes y guías por fase |

## Actualizar el servidor

```
sudo portalkn verificar   # baja main de GitHub y corre todas las pruebas en una copia aparte
sudo portalkn aplicar     # publica exactamente lo verificado
sudo portalkn estado
```

Cada envío a GitHub corre las pruebas (`.github/workflows/pruebas.yml`). Solo se integra a `main` lo que pasa en verde.
