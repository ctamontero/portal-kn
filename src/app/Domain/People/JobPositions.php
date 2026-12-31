<?php

namespace App\Domain\People;

use App\Domain\Audit\AuditLogger;
use App\Domain\Recruitment\Profile;
use App\Models\JobPosition;
use App\Models\Recruitment\Test;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 2.47 · Perfiles de puesto. Se cargan desde un archivo JSON (el contenido es de la empresa y no va en el código del portal),
 * se enlazan con la prueba de selección de cada puesto y con la ficha de cada empleado, y sirven de modelo para comparar
 * el estilo de trabajo de una persona con el esperado para el puesto (orientación, nunca un criterio de decisión).
 */
class JobPositions
{
    private const LISTS = ['supervises', 'coordinates_with', 'decides', 'not_decides', 'indicators', 'tools', 'never'];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** @return array{created: int, updated: int, tests: int} */
    public function import(User $by, array $data): array
    {
        $list = isset($data['positions']) && is_array($data['positions']) ? $data['positions'] : (isset($data['code']) ? [$data] : null);
        if (! $list) {
            throw new \InvalidArgumentException('El archivo no trae perfiles de puesto («positions»).');
        }
        $clean = [];
        foreach ($list as $n => $p) {
            $clean[] = self::normalize(is_array($p) ? $p : [], $n + 1);
        }
        $codes = array_column($clean, 'code');
        if (count($codes) !== count(array_unique($codes))) {
            throw new \InvalidArgumentException('Hay dos perfiles con el mismo código.');
        }

        return DB::transaction(function () use ($by, $clean, $data) {
            $out = ['created' => 0, 'updated' => 0, 'tests' => 0];
            foreach ($clean as $i => $p) {
                // 2.50 · el perfil de reclutamiento se carga aparte: si el archivo no lo trae, se conserva el que ya tenía el puesto
                if ($p['recruitment'] === null) {
                    $p['recruitment'] = JobPosition::where('code', $p['code'])->first()?->definition['recruitment'] ?? null;
                }
                $pos = JobPosition::updateOrCreate(['code' => $p['code']], [
                    'name' => $p['name'], 'area' => $p['area'], 'level' => $p['level'], 'version' => (string) ($data['version'] ?? '1.0'),
                    'definition' => $p, 'sort' => $i + 1, 'is_active' => true, 'updated_by' => $by->id,
                ]);
                $out[$pos->wasRecentlyCreated ? 'created' : 'updated']++;
            }
            foreach ($clean as $p) {
                $pos = JobPosition::where('code', $p['code'])->first();
                $pos->update(['reports_to_id' => $p['reports_to_code'] ? JobPosition::where('code', $p['reports_to_code'])->value('id') : null]);
                if ($p['test_code'] && ($t = Test::where('code', $p['test_code'])->first())) {
                    $t->update(['job_position_id' => $pos->id]);
                    $out['tests']++;
                }
            }
            $this->audit->record('positions.imported', $by, null, null, ['codes' => array_column($clean, 'code'), 'version' => $data['version'] ?? null] + $out);

            return $out;
        });
    }

    public static function normalize(array $p, int $n = 1): array
    {
        $code = strtoupper(trim((string) ($p['code'] ?? '')));
        if (! preg_match('/^[A-Z0-9_-]{2,20}$/', $code)) {
            throw new \InvalidArgumentException("Perfil $n: falta un código válido («code»).");
        }
        $name = trim((string) ($p['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException("Perfil $code: falta el nombre del puesto.");
        }
        $str = fn ($v) => is_scalar($v) ? trim((string) $v) : '';
        $strs = fn ($v) => array_values(array_filter(array_map($str, is_array($v) ? $v : []), fn ($s) => $s !== ''));
        $style = null;
        if (is_array($p['style']['ideal'] ?? null)) {
            $ideal = [];
            foreach (Profile::STYLES as $s) {
                $ideal[$s] = max(0, (int) ($p['style']['ideal'][$s] ?? 0));
            }
            if (abs(array_sum($ideal) - 100) > 1) {
                throw new \InvalidArgumentException("Perfil $code: el estilo esperado (D, I, S, C) debe sumar 100.");
            }
            arsort($ideal);
            $order = array_keys($ideal);
            $style = ['ideal' => array_merge(array_fill_keys(Profile::STYLES, 0), $ideal),
                'primary' => in_array($p['style']['primary'] ?? null, Profile::STYLES, true) ? $p['style']['primary'] : $order[0],
                'secondary' => in_array($p['style']['secondary'] ?? null, Profile::STYLES, true) ? $p['style']['secondary'] : $order[1],
                'why' => $str($p['style']['why'] ?? '')];
        }
        $out = ['code' => $code, 'name' => $name, 'area' => $str($p['area'] ?? '') ?: null, 'level' => $str($p['level'] ?? '') ?: null,
            'reports_to' => $str($p['reports_to'] ?? '') ?: null,
            'reports_to_code' => ($rc = strtoupper($str($p['reports_to_code'] ?? ''))) !== '' && $rc !== $code ? $rc : null,
            'mission' => $str($p['mission'] ?? ''), 'schedule' => $str($p['schedule'] ?? '')];
        foreach (self::LISTS as $k) {
            $out[$k] = $strs($p[$k] ?? []);
        }
        $out['responsibilities'] = array_values(array_filter(array_map(fn ($r) => is_array($r)
            ? ['code' => $str($r['code'] ?? ''), 'name' => $str($r['name'] ?? ''), 'when' => $str($r['when'] ?? '')]
            : ['code' => '', 'name' => $str($r), 'when' => ''], is_array($p['responsibilities'] ?? null) ? $p['responsibilities'] : []), fn ($r) => $r['name'] !== ''));
        $req = is_array($p['requirements'] ?? null) ? $p['requirements'] : [];
        $out['requirements'] = ['education' => $str($req['education'] ?? ''), 'experience' => $str($req['experience'] ?? ''),
            'knowledge' => $strs($req['knowledge'] ?? []), 'certifications' => $strs($req['certifications'] ?? []), 'other' => $strs($req['other'] ?? [])];
        $out['requirements_note'] = $str($p['requirements_note'] ?? '');
        $out['competencies'] = array_values(array_filter(array_map(fn ($c) => is_array($c)
            ? ['name' => $str($c['name'] ?? ''), 'level' => min(5, max(1, (int) ($c['level'] ?? 3))), 'description' => $str($c['description'] ?? '')]
            : ['name' => $str($c), 'level' => 3, 'description' => ''], is_array($p['competencies'] ?? null) ? $p['competencies'] : []), fn ($c) => $c['name'] !== ''));
        $out['style'] = $style;
        $out['growth'] = $str($p['growth'] ?? '');
        $out['probation'] = $str($p['probation'] ?? '');
        $out['test_code'] = ($tc = strtoupper($str($p['test_code'] ?? ''))) !== '' ? $tc : null;
        $out['recruitment'] = is_array($p['recruitment'] ?? null) ? self::normalizeRecruitment($p['recruitment'], $code) : null;

        return $out;
    }

    /**
     * 2.50 · Perfil de reclutamiento del puesto: anuncio de vacante, requisitos del candidato, beneficios, condiciones, proceso de
     * selección, reglas del curso previo, preguntas de entrevista, etapas hasta quedar fijo y notas internas (solo para quien contrata).
     * Acepta el bloque «recruitment» suelto o un archivo {"format":"kn-job-recruitment","recruitment":{…}}.
     */
    public static function normalizeRecruitment(array $r, string $code = ''): array
    {
        $r = is_array($r['recruitment'] ?? null) ? $r['recruitment'] : $r;
        $str = fn ($v) => is_scalar($v) ? trim((string) $v) : '';
        $strs = fn ($v) => array_values(array_filter(array_map($str, is_array($v) ? $v : []), fn ($s) => $s !== ''));
        $rows = function ($v, array $keys) use ($str) {
            $out = [];
            foreach (is_array($v) ? $v : [] as $row) {
                $row = is_array($row) ? $row : [$keys[0] => $row];
                $clean = [];
                foreach ($keys as $k) {
                    $clean[$k] = $str($row[$k] ?? '');
                }
                if ($clean[$keys[0]] !== '') {
                    $out[] = $clean;
                }
            }

            return $out;
        };
        $ad = is_array($r['ad'] ?? null) ? $r['ad'] : [];
        $out = [
            'title' => $str($r['title'] ?? ''),
            'ad' => ['headline' => $str($ad['headline'] ?? ''), 'intro' => $str($ad['intro'] ?? ''), 'highlight' => $str($ad['highlight'] ?? ''),
                'what' => $str($ad['what'] ?? ''), 'looking_for' => $strs($ad['looking_for'] ?? []), 'offer' => $strs($ad['offer'] ?? []),
                'how_to_apply' => $str($ad['how_to_apply'] ?? ''), 'footer' => $str($ad['footer'] ?? '')],
            'summary' => $rows($r['summary'] ?? [], ['label', 'value']),
            'candidate' => $rows($r['candidate'] ?? [], ['aspect', 'required', 'desirable']),
            'benefits' => $rows($r['benefits'] ?? [], ['name', 'detail']),
            'conditions' => $rows($r['conditions'] ?? [], ['name', 'detail']),
            'process' => $rows($r['process'] ?? [], ['step', 'what', 'who', 'looks_for']),
            'course' => ['intro' => $str($r['course']['intro'] ?? ''), 'rules' => $rows($r['course']['rules'] ?? [], ['title', 'detail'])],
            'interview_questions' => $strs($r['interview_questions'] ?? []),
            'path' => $rows($r['path'] ?? [], ['stage', 'relation', 'does']),
            'internal_notes' => $rows($r['internal_notes'] ?? [], ['title', 'detail']),
            'source' => $str($r['source'] ?? ''),
        ];
        if ($out['ad']['headline'] === '' && $out['ad']['intro'] === '' && ! $out['benefits'] && ! $out['process']) {
            throw new \InvalidArgumentException(($code ? "Perfil $code: " : '').'el perfil de reclutamiento no trae anuncio, beneficios ni proceso de selección.');
        }

        return $out;
    }

    /** Datos por completar en lo publicable (texto entre corchetes, p. ej. «RD$[monto]»). @return string[] */
    public static function placeholders(?array $rec): array
    {
        if (! $rec) {
            return [];
        }
        unset($rec['internal_notes'], $rec['source']);
        $found = [];
        array_walk_recursive($rec, function ($v) use (&$found) {
            if (is_string($v) && preg_match_all('/\[[^\[\]]{2,60}\]/u', $v, $m)) {
                array_push($found, ...$m[0]);
            }
        });

        return array_values(array_unique($found));
    }

    public function setRecruitment(User $by, JobPosition $position, ?array $data): void
    {
        $def = $position->definition ?? [];
        $before = isset($def['recruitment']);
        $def['recruitment'] = $data === null ? null : self::normalizeRecruitment($data, $position->code);
        $position->update(['definition' => $def, 'updated_by' => $by->id]);
        $this->audit->record($data === null ? 'positions.recruitment_removed' : 'positions.recruitment_loaded', $by, $position, ['had' => $before],
            ['code' => $position->code, 'placeholders' => self::placeholders($def['recruitment'])]);
    }

    /**
     * Compatibilidad del estilo de una persona con el esperado del puesto: 100 menos la mitad de la suma de diferencias
     * (ambos suman 100), de 0 a 100. Es una orientación para acompañar a la persona, nunca para decidir.
     * @return array{score: int, level: string, label: string}|null
     */
    public static function fit(?array $ideal, ?array $scores): ?array
    {
        if (! $ideal || ! $scores || array_sum(array_map('intval', $scores)) <= 0) {
            return null;
        }
        $diff = 0;
        foreach (Profile::STYLES as $s) {
            $diff += abs((float) ($ideal[$s] ?? 0) - (float) ($scores[$s] ?? 0));
        }
        $score = (int) max(0, min(100, round(100 - $diff / 2)));
        $level = $score >= 70 ? 'alta' : ($score >= 50 ? 'media' : 'baja');

        return ['score' => $score, 'level' => $level, 'label' => ['alta' => 'Compatibilidad alta', 'media' => 'Compatibilidad media', 'baja' => 'Compatibilidad baja'][$level]];
    }

    /** Porcentajes de estilo de la sección G de una evaluación (sin la entrevista). */
    public static function evaluationShares(?array $style): ?array
    {
        $total = (int) ($style['answered'] ?? 0);
        if ($total <= 0) {
            return null;
        }

        return array_map(fn ($s) => (int) round(100 * ((int) ($style['counts'][$s] ?? 0)) / $total), array_combine(Profile::STYLES, Profile::STYLES));
    }
}
