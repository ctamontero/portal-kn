# Portal KN 2.24.0 · KB (base de conocimiento)

## Qué trae
- Menú **KB · Base de conocimiento**: cuatro secciones (ONU y equipos, Instalaciones, Manuales de entrenamiento, Políticas), buscador y lo más reciente.
- **Guías paso a paso** (nuevo tipo de documento de la Biblioteca): pasos con foto o diagrama, consejo y advertencia,
  lista de chequeo con avance, errores comunes y **video** (MP4 hasta 400 MB, se puede adelantar).
- Cada guía o documento se ve **según el puesto** (roles) y puede pedir **«Leí y acepto»** (constancia con informe).
- Un PDF de la Biblioteca entra al KB eligiéndole una sección en su ficha.
- **Paquete de contenido** (.zip con `kb.json`, imágenes, PDF y videos): se carga desde la web (KB → Gestión) o con
  `sudo -u portalkn php /var/www/portal-kn/artisan portalkn:kb-importar paquete.zip`. Es idempotente por código.
  El contenido de la empresa no va en el código (el repositorio es público).
- API de la app: la lista de la Biblioteca trae las secciones, el cuerpo de las guías, la imagen de cada paso y el video.
- Subidas: Nginx 450 MB y PHP 420 MB (videos).

## Instalar
`unzip -o portal-kn-2.24.0.zip && cd portal-kn-2.24.0 && sudo bash deploy/install.sh --update`
