<?php

namespace App\Domain\Recruitment;

use App\Domain\Audit\AuditLogger;
use App\Models\Recruitment\Assessment;
use App\Models\Recruitment\Candidate;
use App\Models\Recruitment\TestVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 2.45 · Ciclo de una evaluación: crear el enlace (con su orden aleatorio), iniciar (el tiempo empieza cuando el candidato
 * pulsa «Estoy listo»), guardar cada respuesta, entregar o vencer, y calificar. El tiempo lo controla el servidor.
 */
class Assessments
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    public function create(User $by, Candidate $candidate, TestVersion $version, string $mode = 'digital'): Assessment
    {
        if ($version->status !== 'published') {
            throw new \InvalidArgumentException('Solo se aplican versiones publicadas.');
        }
        $d = $version->definition;
        $a = Assessment::create([
            'candidate_id' => $candidate->id,
            'test_version_id' => $version->id,
            'version_sha256' => (string) $version->sha256,
            'mode' => $mode,
            'token' => Str::random(40),
            'status' => 'created',
            'layout' => Shuffler::layout($d),
            'time_limit_minutes' => (int) ($d['time_limit_minutes'] ?? 45),
            'answers' => [],
            'relay_state' => $mode === 'digital' && Relay::enabled() ? 'pending' : null,
            'created_by' => $by->id,
        ]);
        $this->audit->record('recruitment.assessment_created', $by, $a, null, ['candidate' => $candidate->name, 'version' => $version->version, 'mode' => $mode]);

        return $a;
    }

    /** El candidato pulsa «Estoy listo, iniciar evaluación». */
    public function start(Assessment $a, string $channel = 'local', array $client = []): Assessment
    {
        return DB::transaction(function () use ($a, $channel, $client) {
            $a = Assessment::whereKey($a->id)->lockForUpdate()->firstOrFail();
            if ($a->status === 'created') {
                $a->fill(['status' => 'started', 'started_at' => now(), 'deadline_at' => now()->addMinutes($a->time_limit_minutes), 'channel' => $channel,
                    'events' => array_merge($a->events ?? [], [['at' => now()->toIso8601String(), 'type' => 'start'] + $client])])->save();
            }

            return $a;
        });
    }

    /**
     * Guarda una respuesta. $display = posición de la opción que vio el candidato (0, 1, 2…), o null para dejarla en blanco.
     */
    public function answer(Assessment $a, int|string $itemId, ?int $display): void
    {
        $this->expireIfOverdue($a);
        if ($a->status !== 'started') {
            throw new \DomainException($a->isFinished() ? 'La evaluación ya terminó.' : 'La evaluación no ha comenzado.');
        }
        $row = collect($a->layout)->first(fn ($r) => (string) $r['id'] === (string) $itemId);
        if (! $row) {
            throw new \InvalidArgumentException('Pregunta no válida.');
        }
        if ($display !== null && ! isset($row['opts'][$display])) {
            throw new \InvalidArgumentException('Opción no válida.');
        }
        DB::transaction(function () use ($a, $row, $display) {
            $fresh = Assessment::whereKey($a->id)->lockForUpdate()->firstOrFail();
            $answers = $fresh->answers ?? [];
            $answers[(string) $row['id']] = $display === null ? '' : $row['opts'][$display];
            $fresh->forceFill(['answers' => $answers])->save();
            $a->setRawAttributes($fresh->getAttributes(), true);
        });
    }

    /** Registra que el candidato salió de la página (cambió de pestaña o de aplicación). */
    public function event(Assessment $a, string $type): void
    {
        if ($a->status !== 'started' || ! in_array($type, ['blur', 'focus', 'reload'], true)) {
            return;
        }
        $events = $a->events ?? [];
        if (count($events) < 300) {
            $events[] = ['at' => now()->toIso8601String(), 'type' => $type];
            $a->forceFill(['events' => $events])->save();
        }
    }

    public function submit(Assessment $a, string $status = 'submitted'): Assessment
    {
        return DB::transaction(function () use ($a, $status) {
            $a = Assessment::whereKey($a->id)->lockForUpdate()->with('version')->firstOrFail();
            if (! in_array($a->status, ['started', 'created'], true)) {
                return $a;
            }
            $a->forceFill(['status' => $status, 'submitted_at' => now()])->save();

            return $this->grade($a);
        });
    }

    /** Califica contra la versión exacta con que se evaluó. */
    public function grade(Assessment $a): Assessment
    {
        $a->loadMissing('version');
        $d = $a->version->definition;
        $answers = [];
        foreach ($d['items'] as $it) {
            $answers[(string) $it['id']] = (string) (($a->answers ?? [])[(string) $it['id']] ?? '');
        }
        $r = Grader::grade($d, $answers);
        $a->forceFill(['result' => $r, 'total' => $r['total']])->save();

        return $a;
    }

    public function expireIfOverdue(Assessment $a): bool
    {
        // En la página pública se espera a recoger las últimas respuestas (10 min de margen)
        $grace = $a->channel === 'relay' || in_array($a->relay_state, ['pending', 'pushed'], true) ? 600 : 20;
        if ($a->status === 'started' && $a->deadline_at && now()->greaterThanOrEqualTo($a->deadline_at->copy()->addSeconds($grace))) {
            $this->submit($a, 'expired');
            $a->refresh();

            return true;
        }

        return false;
    }

    /** Las que se quedaron abiertas con el tiempo vencido (tarea de cada minuto). */
    public function expireOverdue(): int
    {
        $n = 0;
        Assessment::where('status', 'started')->where('deadline_at', '<', now()->subSeconds(20))->get()->each(function ($a) use (&$n) {
            $n += $this->expireIfOverdue($a) ? 1 : 0;
        });

        return $n;
    }

    public function cancel(User $by, Assessment $a): void
    {
        if ($a->isFinished()) {
            throw new \DomainException('Una evaluación completada no se anula.');
        }
        $a->forceFill(['status' => 'cancelled'])->save();
        $this->audit->record('recruitment.assessment_cancelled', $by, $a, null, ['candidate' => $a->candidate?->name]);
    }

    /** Lo que se le muestra al candidato: preguntas y opciones en su orden, SIN puntajes ni claves. */
    public static function forCandidate(Assessment $a): array
    {
        $d = $a->version->definition;
        $items = Instrument::itemsById($d);
        $sections = collect($d['sections'])->keyBy('id');
        $answers = $a->answers ?? [];

        return [
            'title' => $d['title'] ?? $a->version->test?->name,
            'candidate' => $a->candidate?->name,
            'minutes' => $a->time_limit_minutes,
            'questions' => array_values(array_map(function ($row, $i) use ($items, $sections, $answers) {
                $it = $items[$row['id']];
                $byKey = collect($it['options'])->keyBy('key');
                $chosen = $answers[(string) $row['id']] ?? '';

                return [
                    'n' => $i + 1,
                    'id' => $row['id'],
                    'section' => $sections[$it['section']]['name'] ?? '',
                    'text' => $it['text'],
                    'options' => array_map(fn ($k) => $byKey[$k]['text'], $row['opts']),
                    'chosen' => ($pos = $chosen !== '' && $chosen !== 'MULTI' ? array_search($chosen, $row['opts'], true) : false) === false ? null : $pos,
                ];
            }, $a->layout, array_keys($a->layout))),
        ];
    }
}
