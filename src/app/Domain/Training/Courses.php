<?php

namespace App\Domain\Training;

use App\Domain\Audit\AuditLogger;
use App\Models\JobPosition;
use App\Models\Training\Course;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use ZipArchive;

/**
 * 2.48 · Carga de cursos de inducción desde un paquete zip (course.json + carpeta media/). El contenido de la empresa viaja en
 * el paquete, no en el código. Cada versión queda guardada; al cargar una versión nueva, la anterior se desactiva y quien ya
 * estaba inscrito en ella la termina igual.
 */
class Courses
{
    public const BLOCKS = ['text', 'callout', 'video', 'sim', 'steps', 'image', 'table'];

    public const MEDIA = ['mp4', 'webm', 'jpg', 'jpeg', 'png', 'webp', 'svg', 'html', 'mp3', 'pdf'];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public static function root(): string
    {
        return storage_path('app/private/training');
    }

    public function import(User $by, string $zipPath): Course
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \InvalidArgumentException('El paquete no es un zip válido.');
        }
        $files = [];
        $prefix = null;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === '' || str_ends_with($name, '/') || str_contains($name, '..') || str_starts_with($name, '/') || str_contains($name, '\\')) {
                continue;
            }
            $files[] = $name;
            if (basename($name) === 'course.json') {
                $prefix = dirname($name) === '.' ? '' : dirname($name).'/';
            }
        }
        if ($prefix === null) {
            $zip->close();
            throw new \InvalidArgumentException('El paquete no trae course.json.');
        }
        $raw = json_decode((string) $zip->getFromName($prefix.'course.json'), true);
        if (! is_array($raw)) {
            $zip->close();
            throw new \InvalidArgumentException('course.json no es un JSON válido.');
        }
        $media = [];
        foreach ($files as $f) {
            if (str_starts_with($f, $prefix.'media/')) {
                $media[substr($f, strlen($prefix))] = $f;
            }
        }
        $def = self::normalize($raw, array_keys($media));
        if (Course::where('code', $def['code'])->where('version', $def['version'])->exists()) {
            $zip->close();
            throw new \InvalidArgumentException("El curso {$def['code']} versión {$def['version']} ya está cargado. Cambie la versión para cargar cambios.");
        }
        $dir = $def['code'].'-'.$def['version'];
        $target = self::root().'/'.$dir;
        File::deleteDirectory($target);
        File::ensureDirectoryExists($target.'/media', 0750);
        foreach ($media as $rel => $inZip) {
            File::ensureDirectoryExists(dirname($target.'/'.$rel), 0750);
            file_put_contents($target.'/'.$rel, (string) $zip->getFromName($inZip));
        }
        $zip->close();

        return DB::transaction(function () use ($by, $def, $dir) {
            Course::where('code', $def['code'])->update(['is_active' => false]);
            $course = Course::create(['code' => $def['code'], 'version' => $def['version'], 'title' => $def['title'], 'kind' => $def['kind'],
                'job_position_id' => $def['position'] ? JobPosition::where('code', $def['position'])->value('id') : null,
                'definition' => $def, 'media_dir' => $dir, 'is_active' => true, 'sort' => (int) ($def['sort'] ?? 0), 'imported_by' => $by->id]);
            $this->audit->record('training.course_imported', $by, $course, null, ['code' => $def['code'], 'version' => $def['version'],
                'lessons' => count($course->lessons())]);

            return $course;
        });
    }

    /** Valida y limpia la definición. @param list<string> $media rutas «media/…» presentes en el paquete */
    public static function normalize(array $d, array $media): array
    {
        $str = fn ($v) => is_scalar($v) ? trim((string) $v) : '';
        $code = strtoupper($str($d['code'] ?? ''));
        if (! preg_match('/^[A-Z0-9_-]{2,30}$/', $code)) {
            throw new \InvalidArgumentException('Falta un código de curso válido («code»).');
        }
        $version = $str($d['version'] ?? '');
        if (! preg_match('/^[0-9A-Za-z._-]{1,20}$/', $version)) {
            throw new \InvalidArgumentException('Falta la versión del curso («version»).');
        }
        $title = $str($d['title'] ?? '');
        if ($title === '') {
            throw new \InvalidArgumentException('Falta el título del curso.');
        }
        $mediaOk = function (string $src, string $where) use ($media): string {
            $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
            if (! in_array($src, $media, true) || ! in_array($ext, self::MEDIA, true)) {
                throw new \InvalidArgumentException("$where: el archivo «{$src}» no está en la carpeta media/ del paquete o su tipo no se admite.");
            }

            return $src;
        };
        $ids = [];
        $modules = [];
        foreach (is_array($d['modules'] ?? null) ? $d['modules'] : [] as $mi => $m) {
            $lessons = [];
            foreach (is_array($m['lessons'] ?? null) ? $m['lessons'] : [] as $l) {
                $id = strtolower($str($l['id'] ?? ''));
                if (! preg_match('/^[a-z0-9_-]{1,40}$/', $id) || $id === 'final' || isset($ids[$id])) {
                    throw new \InvalidArgumentException('Cada lección necesita un «id» único (letras, números, guiones).');
                }
                $ids[$id] = true;
                $where = "Lección «{$id}»";
                $blocks = [];
                foreach (is_array($l['blocks'] ?? null) ? $l['blocks'] : [] as $b) {
                    $t = $b['type'] ?? '';
                    if (! in_array($t, self::BLOCKS, true)) {
                        throw new \InvalidArgumentException("$where: tipo de bloque desconocido «{$str($t)}».");
                    }
                    $nb = ['type' => $t];
                    switch ($t) {
                        case 'text': $nb['md'] = $str($b['md'] ?? ''); break;
                        case 'callout': $nb += ['tone' => in_array($b['tone'] ?? '', ['info', 'warn', 'danger', 'ok'], true) ? $b['tone'] : 'info', 'title' => $str($b['title'] ?? ''), 'md' => $str($b['md'] ?? '')]; break;
                        case 'video': $nb += ['src' => $mediaOk($str($b['src'] ?? ''), $where), 'poster' => ($p = $str($b['poster'] ?? '')) !== '' ? $mediaOk($p, $where) : null, 'caption' => $str($b['caption'] ?? ''), 'transcript' => $str($b['transcript'] ?? '')]; break;
                        case 'sim': $nb += ['src' => $mediaOk($str($b['src'] ?? ''), $where), 'height' => max(240, min(1200, (int) ($b['height'] ?? 520))), 'caption' => $str($b['caption'] ?? '')]; break;
                        case 'image': $nb += ['src' => $mediaOk($str($b['src'] ?? ''), $where), 'caption' => $str($b['caption'] ?? '')]; break;
                        case 'steps':
                            $nb['items'] = [];
                            foreach (is_array($b['items'] ?? null) ? $b['items'] : [] as $s) {
                                $nb['items'][] = ['title' => $str($s['title'] ?? ''), 'md' => $str($s['md'] ?? ''), 'image' => ($im = $str($s['image'] ?? '')) !== '' ? $mediaOk($im, $where) : null];
                            }
                            $nb['caption'] = $str($b['caption'] ?? '');
                            break;
                        case 'table':
                            $nb['columns'] = array_map($str, is_array($b['columns'] ?? null) ? $b['columns'] : []);
                            $nb['rows'] = array_map(fn ($r) => array_map($str, is_array($r) ? $r : []), is_array($b['rows'] ?? null) ? $b['rows'] : []);
                            $nb['caption'] = $str($b['caption'] ?? '');
                            break;
                    }
                    $blocks[] = $nb;
                }
                $lessons[] = ['id' => $id, 'title' => $str($l['title'] ?? $id), 'minutes' => max(1, (int) ($l['minutes'] ?? 5)),
                    'summary' => $str($l['summary'] ?? ''), 'blocks' => $blocks, 'quiz' => self::questions($l['quiz']['questions'] ?? [], $where)];
            }
            if (! $lessons) {
                continue;
            }
            // 2.48.1 · video de la sección (repaso completo del módulo, de 5 minutos como máximo)
            $mv = null;
            if (is_array($m['video'] ?? null) && ($vs = $str($m['video']['src'] ?? '')) !== '') {
                $mv = ['src' => $mediaOk($vs, 'Módulo '.($mi + 1)), 'poster' => ($vp = $str($m['video']['poster'] ?? '')) !== '' ? $mediaOk($vp, 'Módulo '.($mi + 1)) : null,
                    'caption' => $str($m['video']['caption'] ?? ''), 'duration' => max(0, (int) ($m['video']['duration'] ?? 0))];
            }
            $modules[] = ['id' => 'm'.($mi + 1), 'title' => $str($m['title'] ?? 'Módulo '.($mi + 1)), 'summary' => $str($m['summary'] ?? ''), 'video' => $mv, 'lessons' => $lessons];
        }
        if (! $modules) {
            throw new \InvalidArgumentException('El curso no trae lecciones.');
        }
        $final = null;
        if (! empty($d['final_exam']['questions'])) {
            $qs = self::questions($d['final_exam']['questions'], 'Examen final');
            $final = ['questions' => $qs, 'count' => max(1, min(count($qs), (int) ($d['final_exam']['count'] ?? count($qs))))];
        }
        $field = null;
        if (is_array($d['field_evaluation'] ?? null)) {
            $sections = [];
            $fid = [];
            foreach ($d['field_evaluation']['sections'] ?? [] as $s) {
                $items = [];
                foreach ($s['items'] ?? [] as $it) {
                    $iid = strtolower($str($it['id'] ?? ''));
                    if (! preg_match('/^[a-z0-9_-]{1,40}$/', $iid) || isset($fid[$iid])) {
                        throw new \InvalidArgumentException('Evaluación en campo: cada criterio necesita un «id» único.');
                    }
                    $fid[$iid] = true;
                    $items[] = ['id' => $iid, 'text' => $str($it['text'] ?? ''), 'evidence' => $str($it['evidence'] ?? ''), 'critical' => (bool) ($it['critical'] ?? false)];
                }
                if ($items) {
                    $sections[] = ['name' => $str($s['name'] ?? ''), 'items' => $items];
                }
            }
            if ($sections) {
                $field = ['title' => $str($d['field_evaluation']['title'] ?? 'Evaluación práctica en campo'), 'instructions' => $str($d['field_evaluation']['instructions'] ?? ''),
                    'sections' => $sections, 'pass' => max(1, min(100, (int) ($d['field_evaluation']['pass'] ?? 80))), 'observations' => max(1, min(100, (int) ($d['field_evaluation']['observations'] ?? 60)))];
            }
        }
        $levels = [];
        foreach (is_array($d['levels'] ?? null) ? $d['levels'] : [] as $lv) {
            $levels[] = ['min' => max(0, min(100, (int) ($lv['min'] ?? 0))), 'label' => $str($lv['label'] ?? '')];
        }
        usort($levels, fn ($a, $b) => $b['min'] <=> $a['min']);

        return ['format' => 'kn-course', 'code' => $code, 'version' => $version, 'title' => $title,
            'kind' => ($d['kind'] ?? '') === 'position' ? 'position' : 'general', 'position' => ($p = strtoupper($str($d['position'] ?? ''))) !== '' ? $p : null,
            'description' => $str($d['description'] ?? ''), 'audience' => $str($d['audience'] ?? ''), 'pass_mark' => max(1, min(100, (int) ($d['pass_mark'] ?? 80))),
            'sort' => (int) ($d['sort'] ?? 0), 'levels' => $levels ?: Progress::DEFAULT_LEVELS, 'modules' => $modules, 'final_exam' => $final, 'field_evaluation' => $field];
    }

    private static function questions(mixed $list, string $where): array
    {
        $out = [];
        $seen = [];
        foreach (is_array($list) ? $list : [] as $n => $q) {
            $opts = array_values(array_map(fn ($o) => trim((string) $o), is_array($q['options'] ?? null) ? $q['options'] : []));
            $ans = $q['answer'] ?? null;
            $id = trim((string) ($q['id'] ?? 'q'.($n + 1)));
            if (count($opts) < 2 || count($opts) > 6 || ! is_int($ans) || ! isset($opts[$ans]) || trim((string) ($q['text'] ?? '')) === '' || isset($seen[$id])) {
                throw new \InvalidArgumentException("$where: la pregunta ".($n + 1).' necesita texto, de 2 a 6 opciones, la respuesta correcta («answer», desde 0) y un id único.');
            }
            $seen[$id] = true;
            $out[] = ['id' => $id, 'text' => trim((string) $q['text']), 'options' => $opts, 'answer' => $ans,
                'explain' => trim((string) ($q['explain'] ?? '')), 'critical' => (bool) ($q['critical'] ?? false)];
        }

        return $out;
    }
}
