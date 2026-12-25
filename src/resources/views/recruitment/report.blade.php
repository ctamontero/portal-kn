@extends('layouts.app')
@section('title', 'Evaluación · '.$a->candidate->name)
@section('content')
@php
    $r = $a->result ?? [];
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $answers = $a->answers ?? [];
    $sectionNames = collect($d['sections'])->pluck('name', 'id');
    $level = $r['band_level'] ?? null;
    $bandClass = $level === null ? 'off' : ($level === 0 || $level === 1 ? 'ok' : ($level === 2 ? 'warn' : 'bad'));
    $blurs = collect($a->events ?? [])->where('type', 'blur')->count();
@endphp
<style>
    .rep h2{margin:22px 0 8px}.rep table td,.rep table th{padding:6px 8px}
    .qrow{border-top:1px solid var(--line);padding:10px 0;break-inside:avoid}
    .qrow ol{margin:6px 0 0;padding-left:0;list-style:none}.qrow li{padding:2px 6px;border-radius:4px}
    .qrow li.best{font-weight:700}.qrow li.chosen{background:#eaf2ff}.qrow li.chosen.zero{background:#fdecec}
    .tag{font-size:11px;border-radius:4px;padding:1px 6px;margin-left:6px}.tag.c{background:#fdecec;color:#a62b35}.tag.k{background:#fff4d6;color:#7a5600}
    .score-big{font-size:42px;font-weight:800;color:var(--blue);line-height:1}
    @media print{.rep .card{box-shadow:none;border:1px solid #ccc;padding:10px}.qrow{font-size:11.5px}.noprint{display:none}}
</style>
<div class="head noprint"><div><h1>Resultado de la evaluación</h1><p class="muted">{{ $a->version->test->name }} · v{{ $a->version->version }}</p></div>
    <div style="display:flex;gap:8px"><a class="btn ghost" href="{{ route('recruitment.index') }}">Volver</a><button class="btn" type="button" onclick="window.print()">🖨 Imprimir / PDF</button></div></div>

<div class="rep">
<div class="card">
    <div style="display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;align-items:flex-start">
        <div>
            <div class="muted small">SOLUCIONES LIVEN, SRL · KAMSYS NETWORK · {{ $d['title'] ?? '' }}</div>
            <h2 style="margin:6px 0">{{ $a->candidate->name }}</h2>
            <div class="small">Código <b>{{ $a->candidate->code }}</b>{{ $a->candidate->position ? ' · '.$a->candidate->position : '' }}</div>
            <div class="small muted">Iniciada {{ $a->started_at?->format('d/m/Y h:i A') ?? '—' }} · entregada {{ $a->submitted_at?->format('d/m/Y h:i A') ?? '—' }}
                @if ($a->started_at && $a->submitted_at) ({{ (int) $a->started_at->diffInMinutes($a->submitted_at) }} min de {{ $a->time_limit_minutes }})@endif
                · {{ $a->statusLabel() }}</div>
        </div>
        <div style="text-align:right">
            <div class="score-big">{{ $fmt($r['total'] ?? 0) }}<span style="font-size:18px;color:var(--muted)"> / {{ $fmt($r['max'] ?? 100) }}</span></div>
            <span class="badge {{ $bandClass }}">{{ $r['band'] ?? '' }}</span>
        </div>
    </div>

    <h2>Puntuación por sección</h2>
    <table>
        <tr><th>Sección</th><th style="text-align:right">Puntos</th><th style="text-align:right">Máximo</th><th style="text-align:right">Mínimo recomendado</th></tr>
        @foreach (collect($d['sections'])->whereNotIn('id', \App\Domain\Recruitment\Instrument::styleSections($d)) as $s)
            @php($sec = $r['sections'][$s['id']] ?? ['score' => 0, 'max' => 0])
            @php($ctl = $r['controls'][$s['id']] ?? null)
            <tr><td>{{ $s['id'] }}. {{ $s['name'] }}</td><td style="text-align:right"><b>{{ $fmt($sec['score']) }}</b></td><td style="text-align:right">{{ $fmt($sec['max']) }}</td>
                <td style="text-align:right">@if ($ctl)<span class="badge {{ $ctl['ok'] ? 'ok' : 'bad' }}">{{ $ctl['ok'] ? '✓' : '✗' }} {{ $fmt($ctl['min']) }}</span>@else — @endif</td></tr>
        @endforeach
    </table>

    <h2>Alertas para la entrevista</h2>
    <ul class="small">
        <li><b>Respuestas críticas con 0 puntos:</b> {{ ($r['critical_zero'] ?? []) ? implode(', ', array_map(fn ($id) => 'pregunta '.$id, $r['critical_zero'])) : 'ninguna' }}</li>
        <li><b>Respuestas inconsistentes</b> (pares que miden lo mismo): {{ ($r['inconsistent'] ?? []) ? implode('; ', array_map(fn ($p) => $p[0].' y '.$p[1], $r['inconsistent'])) : 'ninguna' }}</li>
        <li><b>Sin responder:</b> {{ count($r['blanks'] ?? []) }}{{ ($r['multi'] ?? []) ? ' · marcas múltiples: '.count($r['multi']) : '' }}</li>
        <li><b>Salidas de la página durante la prueba:</b> {{ $blurs }}</li>
    </ul>
    @if (! empty($r['note']))<p class="small muted">{{ $r['note'] }}</p>@endif
    @if (! empty($r['style']))
        @php($labels = ($d['profile']['labels'] ?? []) + \App\Domain\Recruitment\Profile::DEFAULT_LABELS)
        @php($st = $r['style'])
        <h2>Estilo de trabajo (lo que el candidato dice de sí)</h2>
        <p class="small muted">Respondió {{ $st['answered'] }} de {{ $st['total'] }}. No puntúa; se completa con lo observado en la entrevista.</p>
        @foreach (\App\Domain\Recruitment\Profile::STYLES as $k)
            @php($pct = $st['answered'] ? round(100 * $st['counts'][$k] / $st['answered']) : 0)
            <div class="small" style="display:grid;grid-template-columns:200px 1fr 40px;gap:8px;align-items:center;margin:3px 0">
                <span>{{ $labels[$k] }}</span><div style="height:10px;background:var(--soft);border-radius:6px;overflow:hidden"><span style="display:block;height:100%;width:{{ $pct }}%;background:var(--blue)"></span></div><span>{{ $pct }}%</span></div>
        @endforeach
    @endif
    {{-- 2.47 · comparación con el estilo esperado del puesto --}}
    @php($jp = $a->version->test->position)
    @if ($jp && $jp->idealStyle())
        @php($shares = \App\Domain\People\JobPositions::evaluationShares($r['style'] ?? null))
        <h2>Perfil del puesto: {{ $jp->name }}</h2>
        @include('people.positions._style', ['ideal' => $jp->idealStyle()] + ($shares ? ['scores' => $shares] : []))
        <p class="small">@include('people.positions._fit', ['fit' => \App\Domain\People\JobPositions::fit($jp->idealStyle(), $shares)])
            <span class="muted">Solo con lo que el candidato dice de sí; la entrevista completa el perfil. Orientación, no criterio de decisión.</span></p>
    @endif
    @php($interview = \App\Models\Recruitment\Interview::where('assessment_id', $a->id)->first())
    @php($profile = \App\Models\WorkProfile::where('assessment_id', $a->id)->where('source', 'seleccion')->first())
    <div class="noprint" style="display:flex;gap:8px;flex-wrap:wrap;margin:14px 0 4px">
        @if ($a->isFinished())<a class="btn" href="{{ route('recruitment.interview', $a) }}">{{ $interview?->isFinal() ? '🗂 Ver entrevista' : ($interview ? '✏ Seguir la entrevista' : '🗣 Hacer la entrevista') }}</a>@endif
        @if ($a->candidate->employee)
            <span class="badge ok">Ficha: {{ $a->candidate->employee->fullName() }}</span>
        @elseif ($interview?->isFinal())
            <form method="post" action="{{ route('recruitment.link', $a) }}" style="display:flex;gap:6px;align-items:center">@csrf
                <select name="employee_id" required><option value="">Enlazar con la ficha del empleado…</option>
                    @foreach (\App\Models\Employee::whereDoesntHave('workProfiles')->orderBy('first_name')->get() as $e)<option value="{{ $e->id }}">{{ $e->fullName() }}{{ $e->code ? ' · '.$e->code : '' }}</option>@endforeach
                </select><button class="btn ghost" type="submit">Enlazar</button></form>
        @endif
    </div>
    @if ($interview?->isFinal())
        <p class="small"><b>Entrevista:</b> {{ $fmt($interview->score) }}/100 · {{ \App\Models\Recruitment\Interview::DECISIONS[$interview->decision] ?? '' }}{{ $interview->references_checked ? ' · referencias verificadas' : '' }}
            @if ($profile) · <b>Perfil:</b> {{ $profile->label }}@endif</p>
    @endif
    <p class="small muted">Versión {{ $a->version->version }} · huella SHA-256 {{ $a->version_sha256 }} · orden aleatorio propio de esta evaluación.</p>
</div>

<div class="card">
    <h2 style="margin-top:0">Respuestas</h2>
    <p class="small muted">En el orden en que las vio el candidato. En negrita, la respuesta esperada (la de mayor puntaje); resaltada, la elegida. En las de estilo, la letra es el estilo de la opción.</p>
    @php($sec = null)
    @foreach ($a->layout as $i => $row)
        @php($it = $items[$row['id']])
        @if ($it['section'] !== $sec)
            @php($sec = $it['section'])
            <h3 style="margin:18px 0 4px;color:var(--blue)">{{ $sec }}. {{ $sectionNames[$sec] ?? '' }}</h3>
        @endif
        @php($chosen = (string) ($answers[(string) $row['id']] ?? ''))
        @php($pts = $r['items'][$row['id']] ?? ($r['items'][(string) $row['id']] ?? 0))
        @php($best = \App\Domain\Recruitment\Instrument::bestKey($it))
        <div class="qrow">
            <div><b>{{ $i + 1 }}.</b> {{ $it['text'] }} <span class="muted small">(n.º {{ $it['id'] }} del banco)</span>
                @if (! empty($it['critical']))<span class="tag c">crítica</span>@endif
                <span style="float:right">@if (! empty($it['unscored']))<span class="muted small">estilo</span>@else<b>{{ $fmt($pts) }}</b> pts @endif</span></div>
            <ol>
                @foreach ($row['opts'] as $j => $key)
                    @php($o = collect($it['options'])->firstWhere('key', $key))
                    <li @class(['best' => $key === $best && empty($it['unscored']), 'chosen' => $key === $chosen, 'zero' => $key === $chosen && $pts == 0])>
                        {{ chr(65 + $j) }}) {{ $o['text'] }} <span class="muted small">· {{ ! empty($it['unscored']) ? ($o['style'] ?? '') : $fmt($o['score']) }}</span>{{ $key === $chosen ? '  ← elegida' : '' }}</li>
                @endforeach
            </ol>
            @if ($chosen === '')<div class="small err" style="color:var(--bad)">Sin responder</div>@endif
        </div>
    @endforeach
</div>
</div>
@endsection
