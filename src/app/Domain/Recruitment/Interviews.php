<?php

namespace App\Domain\Recruitment;

use App\Domain\Audit\AuditLogger;
use App\Models\Recruitment\Assessment;
use App\Models\Recruitment\Interview;
use App\Models\User;
use App\Models\WorkProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 2.46 · Entrevista estructurada después de la evaluación: guía (de la prueba o genérica), preguntas de seguimiento a partir de
 * las alertas del resultado, calificación 1–5 por competencia, conductas de estilo observadas, decisión y perfil de estilo.
 */
class Interviews
{
    /** Guía genérica para pruebas que no traen la suya. */
    public const DEFAULT_GUIDE = [
        'duration_minutes' => 35,
        'procedure' => [
            'Antes: lea el informe de la evaluación y sus alertas.',
            'Apertura: salude, explique la duración y que tomará notas; confirme datos y horario.',
            'Haga las mismas preguntas a todos los candidatos, en el mismo orden, y pida ejemplos reales (situación, qué hizo, resultado).',
            'Pregunte por cada alerta de la evaluación sin acusar.',
            'Cierre: explique condiciones, normas y próximos pasos.',
            'Califique cada competencia del 1 al 5 con base en evidencias, sin el candidato presente.',
            'Verifique referencias antes de la oferta. Ninguna decisión se toma solo por el estilo de trabajo.',
        ],
        'scale' => ['1' => 'Sin evidencia o contraria a lo esperado', '2' => 'Evidencia débil', '3' => 'Evidencia aceptable', '4' => 'Evidencia clara con ejemplos', '5' => 'Evidencia sobresaliente'],
        'competencies' => [
            ['id' => 'responsabilidad', 'name' => 'Responsabilidad y confiabilidad', 'weight' => 25, 'critical' => true, 'questions' => ['Cuénteme de una vez que cometió un error en el trabajo. ¿Qué hizo?', '¿Cómo se asegura de cumplir lo que promete?'], 'look_for' => 'Asume errores, informa, cumple.'],
            ['id' => 'integridad', 'name' => 'Integridad y cumplimiento', 'weight' => 25, 'critical' => true, 'questions' => ['¿Alguna vez le pidieron hacer algo indebido? ¿Qué hizo?', '¿Qué hace con un material o dinero de la empresa que sobra?'], 'look_for' => 'Rechaza presiones indebidas, registra la realidad.'],
            ['id' => 'servicio', 'name' => 'Servicio y comunicación', 'weight' => 20, 'questions' => ['Cuénteme de un cliente difícil que atendió.', '¿Cómo explica algo técnico a alguien que no sabe?'], 'look_for' => 'Escucha, calma, claridad.'],
            ['id' => 'equipo', 'name' => 'Trabajo en equipo y autocontrol', 'weight' => 15, 'questions' => ['Cuénteme de un desacuerdo con un compañero o jefe.'], 'look_for' => 'Respeto, solución, acepta corrección.'],
            ['id' => 'conocimiento', 'name' => 'Conocimientos del puesto', 'weight' => 15, 'questions' => ['Explíqueme cómo haría la tarea principal del puesto paso a paso.'], 'look_for' => 'Dominio práctico y seguro.'],
        ],
        'practical' => [],
        'style_indicators' => [
            ['text' => 'Va directo al punto y responde con seguridad', 'style' => 'D'], ['text' => 'Toma la iniciativa y habla de resultados', 'style' => 'D'],
            ['text' => 'Conversa con facilidad y crea confianza rápido', 'style' => 'I'], ['text' => 'Es expresivo y entusiasta', 'style' => 'I'],
            ['text' => 'Escucha con atención y responde con calma', 'style' => 'S'], ['text' => 'Valora la estabilidad y ayudar a otros', 'style' => 'S'],
            ['text' => 'Responde con precisión, datos y orden', 'style' => 'C'], ['text' => 'Pregunta por reglas y procedimientos', 'style' => 'C'],
        ],
        'decision' => Interview::DECISIONS,
        'decision_rule' => 'Recomendado: evaluación de 75 o más, entrevista de 70 o más y sin alertas críticas sin aclarar. Con reservas: evaluación de 65 a 74 o entrevista de 60 a 69. No recomendado: por debajo de eso o con una alerta crítica confirmada.',
        'section_probes' => [],
    ];

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public static function guide(Assessment $a): array
    {
        $g = $a->version->definition['interview'] ?? null;

        return is_array($g) && ! empty($g['competencies']) ? $g + ['decision' => Interview::DECISIONS, 'scale' => self::DEFAULT_GUIDE['scale']] : self::DEFAULT_GUIDE;
    }

    /** Preguntas de seguimiento generadas a partir de las alertas de esta evaluación. @return list<array{kind: string, text: string}> */
    public static function probes(Assessment $a): array
    {
        $d = $a->version->definition;
        $r = $a->result ?? [];
        $items = Instrument::itemsById($d);
        $answers = $a->answers ?? [];
        $chosen = function ($id) use ($items, $answers) {
            $k = (string) ($answers[(string) $id] ?? '');
            $o = $k !== '' ? collect($items[$id]['options'] ?? [])->firstWhere('key', $k) : null;

            return $o ? '«'.$o['text'].'»' : 'no respondió';
        };
        $out = [];
        foreach ($r['critical_zero'] ?? [] as $id) {
            if (isset($items[$id])) {
                $out[] = ['kind' => 'Crítica en 0', 'text' => 'En la situación «'.Str::limit($items[$id]['text'], 140).'» usted eligió '.$chosen($id).'. ¿Por qué lo haría así? ¿Qué pasaría después?'];
            }
        }
        foreach ($r['inconsistent'] ?? [] as [$x, $y]) {
            if (isset($items[$x], $items[$y])) {
                $out[] = ['kind' => 'Respuestas inconsistentes', 'text' => 'En dos situaciones parecidas respondió distinto: «'.Str::limit($items[$x]['text'], 90).'» y «'.Str::limit($items[$y]['text'], 90).'». Cuénteme cómo actuaría usted en realidad.'];
            }
        }
        $probes = $d['interview']['section_probes'] ?? [];
        $names = collect($d['sections'])->pluck('name', 'id');
        foreach ($r['controls'] ?? [] as $s => $c) {
            if (empty($c['ok'])) {
                foreach ($probes[$s] ?? ['Profundice en «'.($names[$s] ?? $s).'»: pida un ejemplo real de su experiencia.'] as $t) {
                    $out[] = ['kind' => 'Bajo el mínimo: '.($names[$s] ?? $s), 'text' => $t];
                }
            }
        }
        if (count($r['blanks'] ?? []) >= 5) {
            $out[] = ['kind' => 'Muchas sin responder', 'text' => 'Dejó '.count($r['blanks']).' preguntas sin responder. ¿Qué le pasó con el tiempo o con las preguntas?'];
        }

        return $out;
    }

    /** Puntaje 0–100 de la entrevista: promedio ponderado de las calificaciones 1–5. */
    public static function score(array $guide, array $ratings): ?float
    {
        $sum = $w = 0.0;
        foreach ($guide['competencies'] as $c) {
            $r = (int) ($ratings[$c['id']] ?? 0);
            if ($r >= 1 && $r <= 5) {
                $sum += ($r - 1) / 4 * 100 * (float) ($c['weight'] ?? 1);
                $w += (float) ($c['weight'] ?? 1);
            }
        }

        return $w > 0 ? round($sum / $w, 1) : null;
    }

    /** Decisión sugerida por la regla de la guía (la decide la persona). */
    public static function suggested(Assessment $a, ?float $interviewScore, array $ratings, array $guide): string
    {
        $total = (float) ($a->total ?? 0);
        $criticalLow = collect($guide['competencies'])->contains(fn ($c) => ! empty($c['critical']) && (int) ($ratings[$c['id']] ?? 0) > 0 && (int) $ratings[$c['id']] <= 2);
        if ($total < 65 || ($interviewScore !== null && $interviewScore < 60) || $criticalLow) {
            return 'no';
        }
        if ($total >= 75 && ($interviewScore ?? 0) >= 70 && empty($a->result['critical_zero'])) {
            return 'recomendado';
        }

        return 'reservas';
    }

    public function save(User $by, Assessment $a, array $data, bool $finalize): Interview
    {
        $guide = self::guide($a);
        $i = Interview::firstOrNew(['assessment_id' => $a->id]);
        if ($i->isFinal()) {
            throw new \DomainException('La entrevista ya está cerrada.');
        }
        $ratings = [];
        foreach ($guide['competencies'] as $c) {
            $v = (int) ($data['ratings'][$c['id']] ?? 0);
            if ($v >= 1 && $v <= 5) {
                $ratings[$c['id']] = $v;
            }
        }
        $observed = array_values(array_filter(array_map('intval', $data['observed'] ?? []), fn ($n) => isset($guide['style_indicators'][$n])));
        $i->fill([
            'held_at' => $data['held_at'] ?? now(),
            'interviewers' => $data['interviewers'] ?? $by->name,
            'ratings' => $ratings,
            'notes' => array_filter(array_map(fn ($t) => mb_substr(trim((string) $t), 0, 3000), $data['notes'] ?? []), fn ($t) => $t !== ''),
            'observed' => $observed,
            'score' => self::score($guide, $ratings),
            'decision' => array_key_exists($data['decision'] ?? '', Interview::DECISIONS) ? $data['decision'] : null,
            'decision_notes' => $data['decision_notes'] ?? null,
            'references_checked' => (bool) ($data['references_checked'] ?? false),
            'created_by' => $i->created_by ?? $by->id,
        ]);
        if ($finalize) {
            $missing = collect($guide['competencies'])->reject(fn ($c) => isset($ratings[$c['id']]))->pluck('name')->all();
            if ($missing) {
                throw new \InvalidArgumentException('Falta calificar: '.implode(', ', $missing).'.');
            }
            if (! $i->decision) {
                throw new \InvalidArgumentException('Elija la decisión.');
            }
        }

        return DB::transaction(function () use ($by, $a, $i, $finalize, $guide) {
            if ($finalize) {
                $i->fill(['status' => 'final', 'finalized_by' => $by->id, 'finalized_at' => now()]);
            }
            $i->save();
            if ($finalize) {
                $this->recordProfile($by, $a, $i, $guide);
                $this->audit->record('recruitment.interview_final', $by, $a, null, ['score' => $i->score, 'decision' => $i->decision]);
            }

            return $i;
        });
    }

    /** Guarda (o actualiza) el perfil de selección; si el candidato ya es empleado, queda en su ficha. */
    public function recordProfile(User $by, Assessment $a, Interview $i, array $guide): WorkProfile
    {
        $d = $a->version->definition;
        $styles = array_map(fn ($n) => $guide['style_indicators'][$n]['style'] ?? null, $i->observed ?? []);
        $p = Profile::compute($d, $a->result['style'] ?? null, array_filter($styles));

        return WorkProfile::updateOrCreate(['assessment_id' => $a->id, 'source' => 'seleccion'], [
            'employee_id' => $a->candidate->employee_id,
            'candidate_id' => $a->candidate_id,
            'model' => 'DISC',
            'scores' => $p['scores'],
            'primary_style' => $p['primary'],
            'secondary_style' => $p['secondary'],
            'label' => $p['label'],
            'detail' => ['sources' => $p['sources'], 'evaluation' => ['total' => $a->total, 'band' => $a->result['band'] ?? null, 'version' => $a->version->label()],
                'interview' => ['score' => $i->score, 'decision' => $i->decision, 'decision_label' => Interview::DECISIONS[$i->decision] ?? null, 'date' => $i->held_at?->toDateString()],
                'position' => $a->candidate->position, 'descriptions' => $d['profile']['descriptions'] ?? null, 'labels' => $d['profile']['labels'] ?? null],
            'recorded_by' => $by->id,
        ]);
    }
}
