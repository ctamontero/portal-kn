<?php

return [
    // 2.20 · Mostrar «Solicitudes del sitio» en el menú (oculto mientras el sitio público no esté publicado)
    'site_requests_menu' => (bool) env('PORTALKN_SITE_REQUESTS_MENU', false),

    // 2.18 · Cierre diario: a quién se envía por correo (separados por coma) y número de WhatsApp de la gerencia (opcional)
    'closing' => [
        'email_to' => env('PORTALKN_CLOSING_EMAIL_TO', ''),
        'whatsapp_to' => env('PORTALKN_CLOSING_WHATSAPP_TO', ''),
    ],

    // 2.16 · Datos de la empresa para cartas y expedientes
    'company' => [
        'name' => env('PORTALKN_COMPANY_NAME', 'Soluciones Liven, S.R.L.'),
        'brand' => env('PORTALKN_COMPANY_BRAND', 'Kamsys Network'),
        'rnc' => env('PORTALKN_COMPANY_RNC'),
        'city' => env('PORTALKN_COMPANY_CITY'),
        'address' => env('PORTALKN_COMPANY_ADDRESS'),
        'phone' => env('PORTALKN_COMPANY_PHONE'),
    ],

    'version' => '2.55.0',

    // 2.51 · Salida automática de los técnicos que no marcaron su salida (HH:MM; PORTALKN_AUTO_OUT=false la apaga)
    'attendance' => ['auto_checkout' => [
        'enabled' => filter_var(env('PORTALKN_AUTO_OUT', true), FILTER_VALIDATE_BOOLEAN),
        'weekdays' => env('PORTALKN_AUTO_OUT_WEEKDAYS', '18:10'),
        'saturday' => env('PORTALKN_AUTO_OUT_SATURDAY', '13:10'),
    ]],

    // 2.26 · Dirección https del portal (Tailscale). Los navegadores solo dan la ubicación en https: si el portal se abre por
    // http, el editor de la red ofrece abrirse aquí. Vacío = no se ofrece.
    'secure_url' => rtrim((string) env('PORTALKN_SECURE_URL', 'https://sicf-stg.tail2a78d5.ts.net/portal'), '/'),
    // 2.27 · Enviar a la dirección https a quien entra por http: «no», «tailscale» (solo quien entra por una IP de Tailscale
    // 100.64.0.0/10) o «todos». Lo pone «sudo portalkn https» cuando la publicación por https funciona.
    'force_https' => strtolower((string) env('PORTALKN_FORCE_HTTPS', 'no')),

    /* Órdenes de campo: minutos sin marcar el siguiente paso antes de avisar al técnico. */
    'orders' => [
        'reminder_minutes' => (int) env('PORTALKN_STEP_REMINDER_MINUTES', 5),
    ],

    /* Ubicación periódica de técnicos (solo la ve la oficina, gerencia y superusuarios). */
    'locations' => [
        'interval_minutes' => (int) env('PORTALKN_LOCATION_INTERVAL', 5),
        'active_interval_minutes' => (int) env('PORTALKN_LOCATION_ACTIVE_INTERVAL', 1),   // 2.34 · con una orden en camino o en trabajo
        'days' => [1, 2, 3, 4, 5, 6],          // lunes (1) a sábado (6)
        'from' => env('PORTALKN_LOCATION_FROM', '08:00'),
        'to' => env('PORTALKN_LOCATION_TO', '20:00'),
        'retention_days' => (int) env('PORTALKN_LOCATION_RETENTION_DAYS', 90),
    ],

    /* Fase 4: app Android de técnicos. */
    'push' => [
        'credentials' => env('FIREBASE_CREDENTIALS'), // ruta del JSON de la cuenta de servicio de Firebase
    ],
    'mobile' => [
        'min_app_version' => env('PORTALKN_MIN_APP_VERSION', '1.0.0'),
        'location_backlog_hours' => 48, // ubicaciones guardadas sin señal que se aceptan después
    ],

    /* 2.6 · Autoservicio: permisos y vacaciones. */
    'leave' => [
        // Código de Trabajo, art. 177: 14 días tras 1 año continuo; 18 tras 5 años. A validar con el contador.
        'vacation_days' => (int) env('PORTALKN_VACATION_DAYS', 14),
        'vacation_days_senior' => (int) env('PORTALKN_VACATION_DAYS_SENIOR', 18),
        'senior_years' => 5,
        // Días laborables que cuenta una solicitud: lunes (1) a sábado (6); el aprobador puede corregir los feriados.
        'workdays' => [1, 2, 3, 4, 5, 6],
        'max_days_ahead' => 365,
    ],

    /*
     * 2.6.1 · Métricas y Bonificaciones (en Mi ficha). Desarrollo futuro: metas, evaluaciones, KPI y SLA
     * con su % de cumplimiento. El técnico verá solo porcentajes, nunca montos; los montos se calcularán
     * aparte y pasarán a la nómina del SICF con el concepto «Pago de bonificaciones».
     */
    'metrics' => [
        'enabled' => false,
        'message' => 'Aquí se mostrarán las métricas de evaluación, KPI\'s, SLA\'s y demás criterios de evaluación y sus bonificaciones mensuales y trimestrales.',
    ],

    /* 2.6 · Reportes de incidentes: archivos adjuntos. */
    'incidents' => [
        'max_files' => 10,
        'max_photo_kb' => 20 * 1024,
        'max_document_kb' => 20 * 1024,
        'max_video_kb' => 100 * 1024,
    ],

    /* Zona horaria de la empresa (República Dominicana, sin horario de verano). */
    'timezone' => env('APP_TIMEZONE', 'America/Santo_Domingo'),

    /*
     * Conexión con el SICF-RD (API firmada con HMAC-SHA256).
     * outbound_secret: clave con la que el portal firma lo que envía al SICF.
     */
    'sicf' => [
        'base_url' => env('SICF_API_URL'),
        'outbound_secret' => env('SICF_API_SECRET'),
    ],

    /*
     * Clientes autorizados a llamar a la API del portal: nombre => clave (≥ 32 caracteres).
     */
    'integration_clients' => array_filter([
        'sicf-rd' => env('PORTALKN_INBOUND_SECRET_SICF'),
    ]),

    /*
     * Base de datos del portal legado de HostGator importada como solo lectura
     * para migrar datos (usuarios en la Fase 1; mapa FTTH, empleados, etc. después).
     */
    'legacy' => [
        'database' => env('LEGACY_DB_DATABASE'),
        'prefix' => env('LEGACY_DB_PREFIX', ''),
    ],

    /*
     * 2.49 · Acceso facial: motor OpenCV (YuNet + SFace) en un entorno Python propio, instalado por deploy/face/setup-face.sh.
     * Umbrales de similitud (coseno de SFace): de frente y con la cabeza girada.
     */
    'face' => [
        'python' => env('PORTALKN_FACE_PYTHON', '/opt/portal-kn-face/venv/bin/python'),
        'script' => env('PORTALKN_FACE_SCRIPT', '/opt/portal-kn-face/kn_face.py'),
        // 2.54 · «rapido»: una sola foto de frente (más rápido, sin giros de cabeza); «poses»: 3 poses al azar (prueba de vida).
        'mode' => env('PORTALKN_FACE_MODE', 'rapido'),
        // En modo rápido se exige más parecido, porque no hay giros que prueben que es una persona presente.
        'quick_threshold' => (float) env('PORTALKN_FACE_QUICK_THRESHOLD', 0.48),
        'threshold' => (float) env('PORTALKN_FACE_THRESHOLD', 0.42),
        'turn_threshold' => (float) env('PORTALKN_FACE_TURN_THRESHOLD', 0.34),
        'password_days' => (int) env('PORTALKN_FACE_PASSWORD_DAYS', 30),
        'max_failures' => 3,
    ],
];
