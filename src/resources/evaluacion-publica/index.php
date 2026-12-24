<?php
/**
 * Portal KN 2.45 · Evaluación pública de candidatos (relevo en el hosting de solucionesliven.com).
 *
 * - El candidato abre /seleccion/candidato/{enlace}: ve solo preguntas y opciones (sin puntajes ni clave) y el tiempo empieza al pulsar «Estoy listo».
 * - El portal (desde la oficina, sin abrir puertos) ENVÍA cada evaluación y RECOGE las respuestas por /seleccion/api/*, con firma HMAC.
 * - La calificación se hace en el portal. Al recoger una evaluación terminada, el portal pide borrarla de aquí.
 * Requiere PHP 8.0+ con PDO SQLite (habitual en cPanel).
 */
declare(strict_types=1);

$cfgFile = __DIR__.'/config.php';
$cfg = is_file($cfgFile) ? require $cfgFile : [];
$secret = (string) ($cfg['secret'] ?? '');
$base = rtrim((string) ($cfg['base_path'] ?? '/seleccion'), '/');
$company = (string) ($cfg['company'] ?? 'SOLUCIONES LIVEN, SRL · KAMSYS NETWORK');

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');

function db(): PDO
{
    static $pdo = null;
    if ($pdo) {
        return $pdo;
    }
    $dir = __DIR__.'/datos';
    if (! is_dir($dir)) {
        mkdir($dir, 0750, true);
    }
    $pdo = new PDO('sqlite:'.$dir.'/evaluaciones.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('PRAGMA journal_mode=WAL');
    $pdo->exec('CREATE TABLE IF NOT EXISTS evaluaciones (
        token TEXT PRIMARY KEY, paquete TEXT NOT NULL, estado TEXT NOT NULL DEFAULT "created", minutos INTEGER NOT NULL,
        iniciada INTEGER, limite INTEGER, entregada INTEGER, respuestas TEXT NOT NULL DEFAULT "{}", eventos TEXT NOT NULL DEFAULT "[]",
        cambiada INTEGER NOT NULL, creada INTEGER NOT NULL)');

    return $pdo;
}

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function body(): array
{
    $raw = file_get_contents('php://input') ?: '';
    $d = json_decode($raw, true);

    return is_array($d) ? $d : [];
}

function find(string $token): ?array
{
    $st = db()->prepare('SELECT * FROM evaluaciones WHERE token = ?');
    $st->execute([$token]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    if (! $r) {
        return null;
    }
    // Tiempo vencido: se cierra con lo respondido
    if ($r['estado'] === 'started' && time() >= (int) $r['limite'] + 20) {
        db()->prepare('UPDATE evaluaciones SET estado = "expired", entregada = ?, cambiada = ? WHERE token = ?')->execute([time(), time(), $token]);
        $r['estado'] = 'expired';
    }

    return $r;
}

function left(array $r): ?int
{
    return $r['limite'] ? max(0, (int) $r['limite'] - time()) : null;
}

function for_candidate(array $r): array
{
    $p = json_decode($r['paquete'], true);
    $ans = json_decode($r['respuestas'], true) ?: [];
    foreach ($p['questions'] as &$q) {
        $q['chosen'] = array_key_exists((string) $q['id'], $ans) && $ans[(string) $q['id']] !== null ? (int) $ans[(string) $q['id']] : null;
    }

    return ['title' => $p['title'], 'candidate' => $p['candidate'], 'minutes' => (int) $r['minutos'], 'questions' => $p['questions']];
}

$path = '/'.trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
if (str_starts_with($path, $base)) {
    $path = substr($path, strlen($base)) ?: '/';
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ------------------------------------------------------------------ API del portal (firmada)
if (str_starts_with($path, '/api/')) {
    if ($secret === '' || strlen($secret) < 32) {
        json_out(['error' => 'Relevo sin configurar'], 503);
    }
    $raw = file_get_contents('php://input') ?: '';
    $ts = (int) ($_SERVER['HTTP_X_KN_TIME'] ?? 0);
    $sig = (string) ($_SERVER['HTTP_X_KN_SIGN'] ?? '');
    if (abs(time() - $ts) > 300 || ! hash_equals(hash_hmac('sha256', $ts."\n".$path."\n".$raw, $secret), $sig)) {
        json_out(['error' => 'Firma no válida'], 401);
    }
    $in = json_decode($raw, true) ?: [];
    if ($path === '/api/ping') {
        json_out(['ok' => true, 'time' => time(), 'php' => PHP_VERSION]);
    }
    if ($path === '/api/push' && $method === 'POST') {
        $n = 0;
        foreach ($in['evaluations'] ?? [] as $e) {
            if (! preg_match('/^[A-Za-z0-9]{20,48}$/', (string) ($e['token'] ?? ''))) {
                continue;
            }
            $paquete = json_encode(['title' => (string) $e['title'], 'candidate' => (string) $e['candidate'], 'questions' => $e['questions']], JSON_UNESCAPED_UNICODE);
            db()->prepare('INSERT INTO evaluaciones (token, paquete, minutos, cambiada, creada) VALUES (?, ?, ?, ?, ?)
                ON CONFLICT(token) DO UPDATE SET paquete = excluded.paquete, minutos = excluded.minutos')
                ->execute([$e['token'], $paquete, (int) $e['minutes'], time(), time()]);
            $n++;
        }
        json_out(['ok' => true, 'stored' => $n]);
    }
    if ($path === '/api/pull' && $method === 'POST') {
        // Cierra las vencidas y devuelve el estado de todas las que cambiaron
        foreach (db()->query('SELECT token FROM evaluaciones WHERE estado = "started"')->fetchAll(PDO::FETCH_COLUMN) as $t) {
            find($t);
        }
        $rows = db()->query('SELECT token, estado, iniciada, limite, entregada, respuestas, eventos FROM evaluaciones WHERE estado != "created"')->fetchAll(PDO::FETCH_ASSOC);
        json_out(['ok' => true, 'time' => time(), 'evaluations' => array_map(fn ($r) => [
            'token' => $r['token'], 'status' => $r['estado'], 'started_at' => $r['iniciada'] ? (int) $r['iniciada'] : null,
            'deadline_at' => $r['limite'] ? (int) $r['limite'] : null, 'submitted_at' => $r['entregada'] ? (int) $r['entregada'] : null,
            'answers' => json_decode($r['respuestas'], true) ?: new stdClass, 'events' => json_decode($r['eventos'], true) ?: [],
        ], $rows)]);
    }
    if ($path === '/api/forget' && $method === 'POST') {
        $st = db()->prepare('DELETE FROM evaluaciones WHERE token = ?');
        foreach ($in['tokens'] ?? [] as $t) {
            $st->execute([(string) $t]);
        }
        json_out(['ok' => true]);
    }
    json_out(['error' => 'No encontrado'], 404);
}

// ------------------------------------------------------------------ página del candidato
if (preg_match('#^/candidato/([A-Za-z0-9]{20,48})(?:/(iniciar|respuesta|evento|entregar))?$#', $path, $m)) {
    $token = $m[1];
    $action = $m[2] ?? '';
    $r = find($token);
    if (! $r) {
        http_response_code(404);
        $action === '' ? page_message($company, 'Enlace no disponible', 'Este enlace no existe, fue anulado o la evaluación ya fue procesada.') : json_out(['message' => 'No encontrado'], 404);
        exit;
    }
    if ($action === '') {
        page_take($company, $base.'/candidato/'.$token, $r);
        exit;
    }
    if ($method !== 'POST') {
        json_out(['message' => 'Método no permitido'], 405);
    }
    $in = body();
    $now = time();
    if ($action === 'iniciar') {
        if (in_array($r['estado'], ['submitted', 'expired'], true)) {
            json_out(['finished' => true]);
        }
        if ($r['estado'] === 'created') {
            $ev = json_decode($r['eventos'], true) ?: [];
            $ev[] = ['at' => $now, 'type' => 'start', 'ip' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''), 'agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200)];
            db()->prepare('UPDATE evaluaciones SET estado = "started", iniciada = ?, limite = ?, eventos = ?, cambiada = ? WHERE token = ? AND estado = "created"')
                ->execute([$now, $now + 60 * (int) $r['minutos'], json_encode($ev), $now, $token]);
            $r = find($token);
        }
        json_out(['data' => for_candidate($r), 'seconds_left' => left($r)]);
    }
    if ($r['estado'] !== 'started') {
        json_out(['message' => in_array($r['estado'], ['submitted', 'expired'], true) ? 'La evaluación ya terminó.' : 'La evaluación no ha comenzado.',
            'finished' => in_array($r['estado'], ['submitted', 'expired'], true)], $action === 'entregar' ? 200 : 409);
    }
    if ($action === 'respuesta') {
        $p = json_decode($r['paquete'], true);
        $q = null;
        foreach ($p['questions'] as $x) {
            if ((string) $x['id'] === (string) ($in['id'] ?? '')) {
                $q = $x;
            }
        }
        $opt = $in['option'] ?? null;
        if (! $q || ($opt !== null && (! is_int($opt) || $opt < 0 || $opt >= count($q['options'])))) {
            json_out(['message' => 'Respuesta no válida'], 422);
        }
        db()->beginTransaction();
        $cur = db()->prepare('SELECT respuestas FROM evaluaciones WHERE token = ?');
        $cur->execute([$token]);
        $ans = json_decode((string) $cur->fetchColumn(), true) ?: [];
        $ans[(string) $q['id']] = $opt;
        db()->prepare('UPDATE evaluaciones SET respuestas = ?, cambiada = ? WHERE token = ?')->execute([json_encode($ans), $now, $token]);
        db()->commit();
        json_out(['ok' => true, 'seconds_left' => left($r)]);
    }
    if ($action === 'evento') {
        $type = (string) ($in['type'] ?? '');
        $ev = json_decode($r['eventos'], true) ?: [];
        if (in_array($type, ['blur', 'focus'], true) && count($ev) < 300) {
            $ev[] = ['at' => $now, 'type' => $type];
            db()->prepare('UPDATE evaluaciones SET eventos = ? WHERE token = ?')->execute([json_encode($ev), $token]);
        }
        json_out(['ok' => true]);
    }
    if ($action === 'entregar') {
        db()->prepare('UPDATE evaluaciones SET estado = "submitted", entregada = ?, cambiada = ? WHERE token = ? AND estado = "started"')->execute([$now, $now, $token]);
        json_out(['finished' => true]);
    }
}

page_message($company, 'Evaluación de candidatos', 'Para presentar su evaluación, abra el enlace personal que le envió Kamsys Network.');

// ------------------------------------------------------------------ vistas
function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
}

function head(string $title): void
{
    echo '<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow">'
        .'<title>'.e($title).' · Kamsys Network</title><style>'.file_get_contents(__DIR__.'/evaluacion.css').'</style></head><body>';
}

function page_message(string $company, string $title, string $text): void
{
    head($title);
    echo '<main class="wrap"><header><div><small>'.e($company).'</small><h1>EVALUACIÓN DE CANDIDATOS</h1></div></header><section class="card done"><h2>'.e($title).'</h2><p>'.e($text).'</p></section></main></body></html>';
    exit;
}

function page_take(string $company, string $url, array $r): void
{
    $p = json_decode($r['paquete'], true);
    $finished = in_array($r['estado'], ['submitted', 'expired'], true);
    head('Evaluación');
    echo '<main class="wrap" id="ev" data-base="'.e($url).'" data-status="'.e($r['estado']).'" data-left="'.e((string) (left($r) ?? '')).'">';
    echo '<header><div><small>'.e($company).'</small><h1>EVALUACIÓN DE CANDIDATOS</h1><p>'.e((string) $p['title']).'</p></div><span class="badge" data-timer>'.(int) $r['minutos'].' minutos</span></header>';
    if ($finished) {
        echo '<section class="card done"><h2>Evaluación entregada</h2><p>Gracias, '.e((string) $p['candidate']).'. Sus respuestas fueron recibidas. La empresa se comunicará con usted.</p></section>';
    } else {
        echo '<section class="card" data-intro'.($r['estado'] === 'started' ? ' hidden' : '').'><h2>Hola, '.e((string) $p['candidate']).'</h2>'
            .'<p>Esta evaluación tiene <b>'.count($p['questions']).' preguntas</b>. Dispone de <b>'.(int) $r['minutos'].' minutos</b> desde que pulse el botón.</p><ul>'
            .'<li>Elija en cada pregunta la opción que mejor describa lo que usted haría. Hay una sola respuesta por pregunta.</li>'
            .'<li>Cada respuesta se guarda al marcarla. Si se corta la conexión, vuelva a abrir el mismo enlace y continúe.</li>'
            .'<li>Al terminar el tiempo, la evaluación se entrega sola con lo que haya respondido.</li>'
            .'<li>Responda usted solo, sin ayuda ni consultas. Quedan registradas las salidas de esta página.</li></ul>'
            .'<button class="primary" type="button" data-start>Estoy listo, iniciar evaluación</button></section>'
            .'<section data-questions></section><section class="card" data-finish hidden><p data-progress></p><button class="primary" type="button" data-submit>Entregar evaluación</button></section>';
    }
    echo '</main><script>window.EV_DATA = '.json_encode($r['estado'] === 'started' ? for_candidate($r) : null, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP).';</script>';
    echo '<script>'.file_get_contents(__DIR__.'/evaluacion.js').'</script></body></html>';
}
