@extends('layouts.app')
@section('title', 'Entrevista · '.$a->candidate->name)
@section('content')
@php
    $done = $i->isFinal();
    $ratings = old('ratings', $i->ratings ?? []);
    $notes = old('notes', $i->notes ?? []);
    $observed = array_map('intval', old('observed', $i->observed ?? []));
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $labels = ($d['profile']['labels'] ?? []) + \App\Domain\Recruitment\Profile::DEFAULT_LABELS;
@endphp
<style>
    .rate{display:flex;gap:4px;flex-wrap:wrap}.rate label{border:1px solid var(--line);border-radius:8px;padding:4px 10px;cursor:pointer}
    .rate input{margin-right:4px}.comp{border-top:1px solid var(--line);padding:12px 0}.comp ol{margin:6px 0 6px 18px;padding:0}
    .probe{background:#fff6e0;border:1px solid #f3e2b3;border-radius:8px;padding:8px 10px;margin:6px 0}
    .bar{height:10px;background:var(--soft);border-radius:6px;overflow:hidden}.bar span{display:block;height:100%;background:var(--blue)}
    @media print{.noprint{display:none}}
</style>
<div class="head noprint"><div><h1>Entrevista</h1>
    <p class="muted">{{ $a->candidate->name }} · {{ $a->candidate->position ?: 'Sin puesto indicado' }} · evaluación {{ $fmt($a->total) }}/{{ $fmt($a->result['max'] ?? 100) }} · {{ $a->result['band'] ?? '' }}</p></div>
    <div style="display:flex;gap:6px"><a class="btn ghost" href="{{ route('recruitment.show', $a) }}">Ver evaluación</a><button class="btn ghost" type="button" onclick="window.print()">🖨 Imprimir guía</button></div></div>

@if ($done)<div class="alert">Entrevista cerrada el {{ $i->finalized_at->format('d/m/Y h:i A') }}{{ $i->finalizer ? ' por '.$i->finalizer->name : '' }}. Puntaje {{ $fmt($i->score) }}/100 · {{ \App\Models\Recruitment\Interview::DECISIONS[$i->decision] ?? '' }}.</div>@endif

<div class="card">
    <h2 style="margin-top:0">Procedimiento ({{ $guide['duration_minutes'] ?? 40 }} minutos)</h2>
    <ol class="small">@foreach ($guide['procedure'] as $p)<li style="margin:3px 0">{{ $p }}</li>@endforeach</ol>
    <p class="small"><b>Escala:</b> @foreach ($guide['scale'] as $k => $t)<span style="margin-right:10px">{{ $k }} = {{ $t }}</span>@endforeach</p>
</div>

@php($jpRec = $a->version->test->position?->definition['recruitment'] ?? null)
@if ($jpRec && (! empty($jpRec['interview_questions']) || ! empty($jpRec['process'])))
<div class="card">
    <h2 style="margin-top:0">Del perfil de {{ $a->version->test->position->name }}</h2>
    @if (! empty($jpRec['interview_questions']))
        <p class="small" style="margin:0 0 4px"><b>Preguntas sugeridas</b> (anote las respuestas en las observaciones):</p>
        <ol class="small" style="margin:0;padding-left:20px">@foreach ($jpRec['interview_questions'] as $q)<li>{{ $q }}</li>@endforeach</ol>
    @endif
    @if (! empty($jpRec['process']))
        <p class="small noprint" style="margin:8px 0 0"><b>Proceso:</b> {{ implode(' → ', array_column($jpRec['process'], 'step')) }}
            @can('positions.view')· <a href="{{ route('people.positions.show', $a->version->test->position) }}#reclutamiento">ver el perfil de reclutamiento</a>@endcan</p>
    @endif
</div>
@endif

<form method="post" action="{{ route('recruitment.interview.save', $a) }}">
@csrf
<fieldset @disabled($done) style="border:0;padding:0;margin:0">
<div class="card">
    <div class="grid g2">
        <div class="field"><label>Fecha y hora</label><input type="datetime-local" name="held_at" value="{{ old('held_at', ($i->held_at ?? now())->format('Y-m-d\TH:i')) }}"></div>
        <div class="field"><label>Entrevistadores</label><input name="interviewers" maxlength="300" value="{{ old('interviewers', $i->interviewers ?? auth()->user()->name) }}"></div>
    </div>
</div>

<div class="card">
    <h2 style="margin-top:0">1. Seguimiento de las alertas de la evaluación</h2>
    @forelse ($probes as $p)
        <div class="probe"><b class="small">{{ $p['kind'] }}</b><div>{{ $p['text'] }}</div></div>
    @empty
        <p class="muted small">La evaluación no tiene alertas: no hay preguntas de seguimiento.</p>
    @endforelse
    <div class="field"><label>Lo que respondió a las alertas</label><textarea name="notes[alertas]" rows="3" maxlength="3000">{{ $notes['alertas'] ?? '' }}</textarea></div>
</div>

<div class="card">
    <h2 style="margin-top:0">2. Preguntas por competencia</h2>
    <p class="muted small">Haga las mismas preguntas a todos los candidatos. Pida la situación, lo que hizo y el resultado. Califique con evidencias.</p>
    @foreach ($guide['competencies'] as $c)
        <div class="comp">
            <b>{{ $c['name'] }}</b> <span class="muted small">· peso {{ $c['weight'] ?? 1 }}{{ ! empty($c['critical']) ? ' · crítica' : '' }}</span>
            <ol>@foreach ($c['questions'] as $qq)<li>{{ $qq }}</li>@endforeach</ol>
            @if (! empty($c['look_for']))<div class="small muted">Qué buscar: {{ $c['look_for'] }}</div>@endif
            <div class="rate" style="margin:6px 0">
                @for ($n = 1; $n <= 5; $n++)
                    <label><input type="radio" name="ratings[{{ $c['id'] }}]" value="{{ $n }}" @checked((int) ($ratings[$c['id']] ?? 0) === $n)>{{ $n }}</label>
                @endfor
            </div>
            <textarea name="notes[{{ $c['id'] }}]" rows="2" maxlength="3000" placeholder="Evidencias y ejemplos que dio" style="width:100%">{{ $notes[$c['id']] ?? '' }}</textarea>
        </div>
    @endforeach
</div>

@if (! empty($guide['practical']))
<div class="card">
    <h2 style="margin-top:0">3. Ejercicio práctico</h2>
    <ol>@foreach ($guide['practical'] as $p)<li style="margin:4px 0">{{ $p }}</li>@endforeach</ol>
    <textarea name="notes[practico]" rows="3" maxlength="3000" placeholder="Resultado del ejercicio" style="width:100%">{{ $notes['practico'] ?? '' }}</textarea>
</div>
@endif

<div class="card">
    <h2 style="margin-top:0">4. Conductas observadas (estilo de trabajo)</h2>
    <p class="muted small">Marque solo lo que vio durante la entrevista. Junto con lo que el candidato respondió en la evaluación, forma su perfil de estilo de trabajo.</p>
    <div class="grid g2">
        @foreach ($guide['style_indicators'] as $n => $s)
            <label class="check small"><input type="checkbox" name="observed[]" value="{{ $n }}" @checked(in_array($n, $observed, true))> {{ $s['text'] }}</label>
        @endforeach
    </div>
    <h3>Perfil actual</h3>
    <p><b>{{ $preview['label'] }}</b></p>
    @foreach (\App\Domain\Recruitment\Profile::STYLES as $st)
        <div class="small" style="display:grid;grid-template-columns:200px 1fr 40px;gap:8px;align-items:center;margin:3px 0">
            <span>{{ $labels[$st] }}</span><div class="bar"><span style="width:{{ $preview['scores'][$st] }}%"></span></div><span>{{ $preview['scores'][$st] }}%</span></div>
    @endforeach
    @php($jp = $a->version->test->position)
    @if ($jp && $jp->idealStyle())
        <p class="small" style="margin:6px 0 2px">Comparado con el perfil de <b>{{ $jp->name }}</b>: @include('people.positions._fit', ['fit' => \App\Domain\People\JobPositions::fit($jp->idealStyle(), $preview['scores'])])</p>
        @include('people.positions._style', ['ideal' => $jp->idealStyle(), 'scores' => $preview['scores']])
    @endif
    <p class="muted small">Evaluación: {{ $preview['sources']['evaluation'] ? 'sí' : 'sin sección de estilo' }} · entrevista: {{ $preview['sources']['interview'] ? 'sí' : 'sin marcar' }}. Se actualiza al guardar.</p>
</div>

<div class="card">
    <h2 style="margin-top:0">5. Decisión</h2>
    <p class="small">{{ $guide['decision_rule'] ?? '' }}</p>
    <p class="small">Sugerida por la regla con lo guardado: <b>{{ \App\Models\Recruitment\Interview::DECISIONS[$suggested] }}</b>@if ($i->score !== null) · entrevista {{ $fmt($i->score) }}/100 @endif</p>
    <div class="rate">
        @foreach (\App\Models\Recruitment\Interview::DECISIONS as $k => $l)
            <label><input type="radio" name="decision" value="{{ $k }}" @checked(old('decision', $i->decision) === $k)>{{ $l }}</label>
        @endforeach
    </div>
    <div class="field" style="margin-top:8px"><label>Justificación</label><textarea name="decision_notes" rows="3" maxlength="3000">{{ old('decision_notes', $i->decision_notes) }}</textarea></div>
    <label class="check"><input type="hidden" name="references_checked" value="0"><input type="checkbox" name="references_checked" value="1" @checked(old('references_checked', $i->references_checked))> Referencias laborales verificadas</label>
    <div class="field"><label>Observaciones generales</label><textarea name="notes[general]" rows="2" maxlength="3000">{{ $notes['general'] ?? '' }}</textarea></div>
    @unless ($done)
        <div style="display:flex;gap:8px" class="noprint">
            <button class="btn ghost" type="submit" name="accion" value="guardar">Guardar borrador</button>
            <button class="btn" type="submit" name="accion" value="cerrar" onclick="return confirm('¿Cerrar la entrevista? Se guardará el perfil y ya no se podrá cambiar.')">✔ Cerrar entrevista y guardar perfil</button>
        </div>
    @endunless
</div>
</fieldset>
</form>
@endsection
