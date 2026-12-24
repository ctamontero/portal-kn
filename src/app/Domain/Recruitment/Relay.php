<?php

namespace App\Domain\Recruitment;

use App\Models\IntegrationSetting;
use App\Models\Recruitment\Assessment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * 2.45 · Relevo de la evaluación pública (en el hosting de solucionesliven.com).
 * El portal siempre inicia la conexión (sale hacia internet): envía las evaluaciones nuevas y recoge respuestas cada minuto.
 * No se abre ningún puerto en el servidor y la clave de puntuación nunca sale del portal.
 */
class Relay
{
    public const KEY = 'recruitment_relay';

    public function __construct(private readonly Assessments $assessments)
    {
    }

    public static function settings(): IntegrationSetting
    {
        return IntegrationSetting::for(self::KEY);
    }

    public static function enabled(?IntegrationSetting $s = null): bool
    {
        try {
            $s ??= self::settings();
        } catch (\Throwable $e) {
            return false;
        }

        return $s->is_enabled && $s->option('url') && strlen((string) $s->secret) >= 32;
    }

    public static function url(): string
    {
        return rtrim((string) self::settings()->option('url'), '/');
    }

    public static function newSecret(): string
    {
        return Str::random(64);
    }

    /** Llamada firmada: HMAC-SHA256 de «hora \n ruta \n cuerpo». */
    public function call(string $path, array $payload = []): array
    {
        $s = self::settings();
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $base = rtrim((string) $s->option('url'), '/');
        $ts = time();
        $sig = hash_hmac('sha256', $ts."\n".$path."\n".$body, (string) $s->secret);
        $r = Http::timeout(25)->withHeaders(['X-KN-Time' => (string) $ts, 'X-KN-Sign' => $sig, 'Accept' => 'application/json'])
            ->withBody($body, 'application/json')->post($base.$path);
        if (! $r->successful()) {
            throw new \RuntimeException('Relevo '.$path.': HTTP '.$r->status().' '.Str::limit((string) ($r->json('error') ?? $r->body()), 120));
        }

        return (array) $r->json();
    }

    public function ping(): array
    {
        return $this->call('/api/ping');
    }

    /** @return array{pushed: int, collected: int, forgotten: int} */
    public function sync(): array
    {
        $out = ['pushed' => 0, 'collected' => 0, 'forgotten' => 0];
        if (! self::enabled()) {
            return $out;
        }
        // 1. Enviar las nuevas (sin puntajes ni clave)
        $pending = Assessment::with(['version.test', 'candidate'])->where('relay_state', 'pending')->whereIn('status', ['created', 'started'])->limit(50)->get();
        if ($pending->isNotEmpty()) {
            $this->call('/api/push', ['evaluations' => $pending->map(function (Assessment $a) {
                $c = Assessments::forCandidate($a);

                return ['token' => $a->token, 'title' => $c['title'], 'candidate' => $c['candidate'], 'minutes' => $a->time_limit_minutes,
                    'questions' => array_map(fn ($q) => ['n' => $q['n'], 'id' => $q['id'], 'section' => $q['section'], 'text' => $q['text'], 'options' => $q['options']], $c['questions'])];
            })->values()->all()]);
            Assessment::whereIn('id', $pending->pluck('id'))->update(['relay_state' => 'pushed', 'relay_synced_at' => now()]);
            $out['pushed'] = $pending->count();
        }

        // 2. Recoger lo que cambió
        $forget = [];
        $remote = $this->call('/api/pull')['evaluations'] ?? [];
        $byToken = Assessment::with('version')->whereIn('token', array_column($remote, 'token'))->get()->keyBy('token');
        foreach ($remote as $e) {
            $a = $byToken->get($e['token'] ?? '');
            if (! $a || $a->status === 'cancelled') {
                $forget[] = $e['token'];
                continue;
            }
            if ($a->isFinished()) {
                $forget[] = $a->token;
                continue;
            }
            $answers = [];
            foreach ($a->layout as $row) {
                $pos = $e['answers'][(string) $row['id']] ?? null;
                if ($pos !== null && isset($row['opts'][(int) $pos])) {
                    $answers[(string) $row['id']] = $row['opts'][(int) $pos];
                } elseif (array_key_exists((string) $row['id'], (array) $e['answers'])) {
                    $answers[(string) $row['id']] = '';
                }
            }
            $events = array_map(fn ($ev) => ['at' => Carbon::createFromTimestamp((int) ($ev['at'] ?? time()))->toIso8601String()] + $ev, $e['events'] ?? []);
            $a->forceFill([
                'status' => 'started', 'channel' => 'relay', 'answers' => $answers, 'events' => $events,
                'started_at' => $e['started_at'] ? Carbon::createFromTimestamp($e['started_at']) : $a->started_at,
                'deadline_at' => $e['deadline_at'] ? Carbon::createFromTimestamp($e['deadline_at']) : $a->deadline_at,
                'relay_synced_at' => now(),
            ])->save();
            if (in_array($e['status'], ['submitted', 'expired'], true)) {
                $a = $this->assessments->submit($a, $e['status']);
                if ($e['submitted_at']) {
                    $a->forceFill(['submitted_at' => Carbon::createFromTimestamp($e['submitted_at']), 'relay_state' => 'collected'])->save();
                }
                $forget[] = $a->token;
                $out['collected']++;
            }
        }
        // 3. Anuladas en el portal: se borran del relevo
        $cancelled = Assessment::where('status', 'cancelled')->where('relay_state', 'pushed')->pluck('token')->all();
        $forget = array_values(array_unique(array_merge($forget, $cancelled)));
        if ($forget) {
            $this->call('/api/forget', ['tokens' => $forget]);
            Assessment::whereIn('token', $cancelled)->update(['relay_state' => 'collected']);
            $out['forgotten'] = count($forget);
        }
        $s = self::settings();
        $s->config = array_merge($s->config ?? [], ['last_sync' => now()->toIso8601String(), 'last_error' => null]);
        $s->save();

        return $out;
    }

    public static function recordError(string $message): void
    {
        Log::warning('Evaluación pública: '.$message);
        try {
            $s = self::settings();
            $s->config = array_merge($s->config ?? [], ['last_error' => mb_substr($message, 0, 300), 'last_error_at' => now()->toIso8601String()]);
            $s->save();
        } catch (\Throwable $e) {
        }
    }

    /** Paquete para subir al hosting: el relevo con su config.php (incluye la clave; no se comparte). */
    public static function package(): string
    {
        $s = self::settings();
        $src = resource_path('evaluacion-publica');
        $path = parse_url((string) $s->option('url'), PHP_URL_PATH) ?: '/seleccion';
        $config = "<?php\n// Portal KN · Evaluación pública. Generado el ".now()->format('d/m/Y h:i A').". No comparta este archivo: contiene la clave del portal.\nreturn "
            .var_export(['secret' => (string) $s->secret, 'base_path' => rtrim($path, '/'), 'company' => 'SOLUCIONES LIVEN, SRL · KAMSYS NETWORK'], true).";\n";
        $zipPath = tempnam(sys_get_temp_dir(), 'relevo');
        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::OVERWRITE);
        $dir = 'seleccion/';
        $zip->addFile($src.'/index.php', $dir.'index.php');
        $zip->addFile($src.'/.htaccess', $dir.'.htaccess');
        $zip->addFile($src.'/datos/.htaccess', $dir.'datos/.htaccess');
        $zip->addFile($src.'/LEEME.txt', $dir.'LEEME.txt');
        $zip->addFile(public_path('css/evaluacion.css'), $dir.'evaluacion.css');
        $zip->addFile(public_path('js/evaluacion.js'), $dir.'evaluacion.js');
        $zip->addFromString($dir.'config.php', $config);
        $zip->close();
        $data = (string) file_get_contents($zipPath);
        @unlink($zipPath);

        return $data;
    }
}
