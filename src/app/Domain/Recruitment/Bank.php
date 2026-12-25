<?php

namespace App\Domain\Recruitment;

use App\Domain\Audit\AuditLogger;
use App\Models\Recruitment\Test;
use App\Models\Recruitment\TestVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 2.45 · Banco de pruebas con versiones. Para cambiar preguntas, respuestas o puntajes se crea un borrador (copia de la versión vigente),
 * se edita y se publica: la versión anterior queda retirada pero intacta, y las evaluaciones viejas se siguen calificando con la suya.
 */
class Bank
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /**
     * Importa una prueba completa desde su archivo JSON (las preguntas y la clave NO están en el código del portal: se cargan en el servidor).
     * Queda como borrador de su versión para revisarla y publicarla.
     */
    public function importTest(User $by, array $d): TestVersion
    {
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        if ($code === '' || ! preg_match('/^[A-Z0-9_-]{2,40}$/', $code)) {
            throw new \InvalidArgumentException('El archivo no trae un código de prueba válido («code»).');
        }
        if (Test::where('code', $code)->exists()) {
            throw new \InvalidArgumentException('Ya existe la prueba '.$code.'. Para cambiarla, cree una versión nueva y cargue el archivo en el borrador.');
        }
        if (! isset($d['items'], $d['sections'])) {
            throw new \InvalidArgumentException('El archivo no es una prueba válida (JSON con sections e items).');
        }
        return DB::transaction(function () use ($by, $d, $code) {
            $test = Test::create(['code' => $code, 'name' => (string) ($d['title'] ?? $code), 'description' => $d['notes'] ?? null,
                // 2.47 · el archivo puede indicar el puesto («position»: código del perfil de puesto)
                'job_position_id' => is_string($d['position'] ?? null) ? \App\Models\JobPosition::where('code', strtoupper($d['position']))->value('id') : null]);
            $v = TestVersion::create(['test_id' => $test->id, 'version' => (string) ($d['version'] ?? '1.0'), 'status' => 'draft', 'created_by' => $by->id,
                'definition' => self::normalize($d + ['interpretation' => []]), 'notes' => 'Importada desde archivo.']);
            $this->audit->record('recruitment.test_imported', $by, $test, null, ['code' => $code, 'version' => $v->version, 'items' => count($d['items'])]);

            return $v;
        });
    }

    /** Solo lo que pertenece a la definición, en un orden estable (para la huella). */
    public static function normalize(array $d): array
    {
        return [
            'title' => (string) ($d['title'] ?? ''),
            'time_limit_minutes' => (int) ($d['time_limit_minutes'] ?? 45),
            'shuffle' => ['questions' => in_array($d['shuffle']['questions'] ?? 'section', ['section', 'all', 'none'], true) ? $d['shuffle']['questions'] : 'section',
                'options' => (bool) ($d['shuffle']['options'] ?? true)],
            'sections' => array_values(array_map(fn ($s) => ['id' => (string) $s['id'], 'name' => (string) $s['name']], $d['sections'] ?? [])),
            'items' => array_values(array_map(fn ($it) => [
                'id' => (int) $it['id'],
                'section' => (string) $it['section'],
                'text' => (string) $it['text'],
                'critical' => (bool) ($it['critical'] ?? false),
            ] + (! empty($it['unscored']) ? ['unscored' => true] : []) + [
                'options' => array_values(array_map(fn ($o) => ['key' => (string) $o['key'], 'text' => (string) $o['text'], 'score' => (float) $o['score']]
                    + (in_array($o['style'] ?? null, Profile::STYLES, true) ? ['style' => $o['style']] : []), $it['options'] ?? [])),
            ], $d['items'] ?? [])),
            'consistency_pairs' => array_values(array_map(fn ($p) => [(int) $p[0], (int) $p[1]], $d['consistency_pairs'] ?? [])),
            'interpretation' => [
                'bands' => array_values(array_map(fn ($b) => ['min' => (float) $b['min'], 'label' => (string) $b['label']], $d['interpretation']['bands'] ?? [])),
                'minimums' => array_map('floatval', $d['interpretation']['minimums'] ?? []),
                'note' => (string) ($d['interpretation']['note'] ?? ''),
                'consistency_gap' => (float) ($d['interpretation']['consistency_gap'] ?? 1.5),
            ],
        ]
            // 2.46 · guía de entrevista y modelo de estilo de trabajo (opcionales)
            + (is_array($d['interview'] ?? null) ? ['interview' => $d['interview']] : [])
            + (is_array($d['profile'] ?? null) ? ['profile' => $d['profile']] : []);
    }

    public function newTest(User $by, string $code, string $name): Test
    {
        $test = Test::create(['code' => strtoupper(trim($code)), 'name' => trim($name)]);
        TestVersion::create(['test_id' => $test->id, 'version' => '1.0', 'status' => 'draft', 'created_by' => $by->id, 'definition' => self::normalize([
            'title' => $name, 'time_limit_minutes' => 30, 'sections' => [['id' => 'A', 'name' => 'Sección A']], 'items' => [],
            'interpretation' => ['bands' => [['min' => 0, 'label' => 'Resultado']]],
        ])]);
        $this->audit->record('recruitment.test_created', $by, $test, null, ['code' => $test->code]);

        return $test;
    }

    public function draft(User $by, Test $test): TestVersion
    {
        $existing = $test->versions()->where('status', 'draft')->first();
        if ($existing) {
            return $existing;
        }
        $base = $test->current() ?? $test->versions()->orderByDesc('id')->firstOrFail();
        [$major, $minor] = array_pad(array_map('intval', explode('.', $base->version)), 2, 0);
        $next = $major.'.'.($minor + 1);
        while ($test->versions()->where('version', $next)->exists()) {
            $next = $major.'.'.(++$minor + 1);
        }
        $v = TestVersion::create(['test_id' => $test->id, 'version' => $next, 'status' => 'draft', 'definition' => $base->definition, 'created_by' => $by->id,
            'notes' => 'Basada en la versión '.$base->version.'.']);
        $this->audit->record('recruitment.version_draft', $by, $v, null, ['from' => $base->version, 'version' => $next]);

        return $v;
    }

    public function save(TestVersion $draft, array $definition): void
    {
        if ($draft->status !== 'draft') {
            throw new \DomainException('Solo se editan los borradores.');
        }
        $draft->update(['definition' => self::normalize($definition)]);
    }

    /** @return list<string> errores; vacío = publicada */
    public function publish(User $by, TestVersion $draft, ?string $notes = null): array
    {
        $errors = Instrument::validate($draft->definition);
        if ($errors) {
            return $errors;
        }
        DB::transaction(function () use ($by, $draft, $notes) {
            TestVersion::where('test_id', $draft->test_id)->where('status', 'published')->update(['status' => 'retired']);
            $def = self::normalize($draft->definition);
            $draft->update(['definition' => $def, 'sha256' => TestVersion::hash($def), 'status' => 'published', 'published_at' => now(), 'published_by' => $by->id,
                'notes' => $notes ?: $draft->notes]);
        });
        $this->audit->record('recruitment.version_published', $by, $draft, null, ['version' => $draft->version, 'sha256' => $draft->sha256]);

        return [];
    }
}
