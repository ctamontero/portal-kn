@extends('layouts.app')
@section('title', $v->test->name.' · v'.$v->version)
@section('content')
@php
    $draft = $v->status === 'draft';
    $fmt = fn ($n) => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
    $byId = collect($d['sections'])->keyBy('id');
    $mins = $d['interpretation']['minimums'] ?? [];
@endphp
<style>.opt-row{display:grid;grid-template-columns:28px 1fr 90px;gap:6px;align-items:center;margin:4px 0}.item{border-top:1px solid var(--line);padding:10px 0}.item summary{cursor:pointer}</style>
<div class="head"><div><h1>{{ $v->test->name }} · v{{ $v->version }}</h1>
    <p class="muted"><span class="badge {{ $draft ? 'warn' : ($v->status === 'published' ? 'ok' : 'off') }}">{{ \App\Models\Recruitment\TestVersion::STATUSES[$v->status] }}</span>
        {{ count($d['items']) }} preguntas · {{ $fmt($total) }} puntos · {{ $d['time_limit_minutes'] }} minutos
        @if ($v->published_at) · publicada el {{ $v->published_at->format('d/m/Y') }}{{ $v->publisher ? ' por '.$v->publisher->name : '' }}@endif
        · {{ $v->assessments_count }} evaluación(es) con esta versión</p></div>
    <div style="display:flex;gap:6px;flex-wrap:wrap"><a class="btn ghost" href="{{ route('recruitment.bank') }}">Volver</a><a class="btn ghost" href="{{ route('recruitment.bank.export', $v) }}">⬇ JSON</a></div></div>

@if ($draft)
    @if ($errors_list)
        <div class="alert warn"><b>Antes de publicar:</b><ul style="margin:4px 0 0">@foreach ($errors_list as $e)<li>{{ $e }}</li>@endforeach</ul></div>
    @endif
    <div class="card" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
        <form method="post" action="{{ route('recruitment.bank.publish', $v) }}" style="display:flex;gap:8px;align-items:end;flex:1;min-width:300px"
              onsubmit="return confirm('¿Publicar la versión {{ $v->version }}? Quedará congelada y los enlaces nuevos la usarán.')">
            @csrf
            <div class="field" style="flex:1;margin:0"><label>Qué cambió en esta versión</label><input name="notes" maxlength="500" value="{{ $v->notes }}"></div>
            <button class="btn" type="submit" @disabled($errors_list)>✔ Publicar versión</button>
        </form>
        <form method="post" action="{{ route('recruitment.bank.import', $v) }}" enctype="multipart/form-data" style="display:flex;gap:6px;align-items:end">
            @csrf<div class="field" style="margin:0"><label>Cargar desde JSON</label><input type="file" name="file" accept=".json,application/json" required></div><button class="btn ghost" type="submit">Cargar</button>
        </form>
        <form method="post" action="{{ route('recruitment.bank.destroy', $v) }}" onsubmit="return confirm('¿Descartar este borrador?')">@csrf @method('DELETE')<button class="btn ghost" type="submit">Descartar borrador</button></form>
    </div>
@else
    <div class="alert">Versión {{ \App\Models\Recruitment\TestVersion::STATUSES[$v->status] }}: no se edita. Huella SHA-256 <span class="mono">{{ $v->sha256 }}</span>. Para cambiarla, cree una versión nueva desde el banco.</div>
@endif

{{-- Configuración --}}
<form class="card" method="post" action="{{ route('recruitment.bank.settings', $v) }}">
    @csrf @method('PUT')
    <h2 style="margin-top:0">Configuración</h2>
    <fieldset @disabled(! $draft) style="border:0;padding:0;margin:0">
    <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
        <div class="field"><label>Título que ve el candidato</label><input name="title" value="{{ $d['title'] }}" maxlength="200" required></div>
        <div class="field"><label>Tiempo (minutos)</label><input name="time_limit_minutes" type="number" min="5" max="240" value="{{ $d['time_limit_minutes'] }}" required></div>
        <div class="field"><label>Orden de las preguntas</label><select name="shuffle_questions">
            @foreach (['section' => 'Aleatorio dentro de cada sección', 'all' => 'Todas mezcladas', 'none' => 'Fijo'] as $k => $l)<option value="{{ $k }}" @selected(($d['shuffle']['questions'] ?? 'section') === $k)>{{ $l }}</option>@endforeach
        </select></div>
        <div class="field"><label>&nbsp;</label><label class="check"><input type="hidden" name="shuffle_options" value="0"><input type="checkbox" name="shuffle_options" value="1" @checked($d['shuffle']['options'] ?? true)> Opciones en orden aleatorio</label></div>
    </div>
    <h3>Secciones</h3>
    <table class="small" data-rows="sections">
        <tr><th>Letra</th><th>Nombre</th><th style="text-align:right">Máximo</th><th>Mínimo recomendado</th></tr>
        @foreach ($d['sections'] as $i => $s)
            <tr><td><input name="sections[{{ $i }}][id]" value="{{ $s['id'] }}" maxlength="4" style="width:56px" required></td>
                <td><input name="sections[{{ $i }}][name]" value="{{ $s['name'] }}" maxlength="160" style="width:100%" required></td>
                <td style="text-align:right">{{ $fmt($max[$s['id']] ?? 0) }}</td>
                <td><input name="sections[{{ $i }}][min]" type="number" step="0.5" min="0" value="{{ $mins[$s['id']] ?? '' }}" style="width:90px"></td></tr>
        @endforeach
        @if ($draft)
            <tr><td><input name="sections[{{ count($d['sections']) }}][id]" maxlength="4" style="width:56px" placeholder="nueva"></td>
                <td><input name="sections[{{ count($d['sections']) }}][name]" maxlength="160" style="width:100%" placeholder="Nombre de una sección nueva (opcional)"></td><td></td>
                <td><input name="sections[{{ count($d['sections']) }}][min]" type="number" step="0.5" min="0" style="width:90px"></td></tr>
        @endif
    </table>
    <h3>Interpretación del total</h3>
    <table class="small">
        <tr><th>Desde (puntos)</th><th>Texto del resultado</th></tr>
        @foreach (array_merge($d['interpretation']['bands'] ?? [], $draft ? [['min' => '', 'label' => '']] : []) as $i => $b)
            <tr><td><input name="bands[{{ $i }}][min]" type="number" step="0.01" min="0" value="{{ $b['min'] }}" style="width:100px"></td>
                <td><input name="bands[{{ $i }}][label]" value="{{ $b['label'] }}" maxlength="300" style="width:100%"></td></tr>
        @endforeach
    </table>
    <div class="grid g2">
        <div class="field"><label>Pares de consistencia (preguntas que miden lo mismo)</label>
            <input name="pairs" value="{{ collect($d['consistency_pairs'] ?? [])->map(fn ($p) => $p[0].'-'.$p[1])->implode(', ') }}" placeholder="1-38, 10-14">
            <div class="muted small">Se señala cuando la diferencia de puntos entre las dos es igual o mayor que:</div>
            <input name="gap" type="number" step="0.5" min="0" value="{{ $d['interpretation']['consistency_gap'] ?? 1.5 }}" style="width:90px"></div>
        <div class="field"><label>Nota del informe</label><textarea name="note" rows="4" maxlength="1000">{{ $d['interpretation']['note'] ?? '' }}</textarea></div>
    </div>
    @if ($draft)<button class="btn" type="submit">Guardar configuración</button>@endif
    </fieldset>
</form>

{{-- Preguntas --}}
<div class="card">
    <h2 style="margin-top:0">Preguntas</h2>
    <p class="muted small">Las letras A, B, C… son las originales; al candidato se le muestran en orden aleatorio. «Crítica»: si saca 0 se señala para la entrevista.</p>
    @foreach ($d['sections'] as $s)
        <h3 style="color:var(--blue)">{{ $s['id'] }}. {{ $s['name'] }} <span class="muted small">· {{ $fmt($max[$s['id']] ?? 0) }} puntos</span></h3>
        @foreach (collect($d['items'])->where('section', $s['id']) as $it)
            <details class="item" id="p{{ $it['id'] }}">
                <summary><b>{{ $it['id'] }}.</b> {{ $it['text'] }} @if ($it['critical'])<span class="badge bad">crítica</span>@endif</summary>
                @if ($draft)
                    @include('recruitment._item_form', ['it' => $it])
                    <form method="post" action="{{ route('recruitment.bank.item.delete', [$v, $it['id']]) }}" onsubmit="return confirm('¿Quitar la pregunta {{ $it['id'] }} del borrador?')">@csrf @method('DELETE')
                        <button class="btn ghost sm" type="submit">Quitar pregunta</button></form>
                @else
                    <ol type="A" style="margin:6px 0">
                        @foreach ($it['options'] as $o)<li @if ((float) $o['score'] === (float) collect($it['options'])->max('score')) style="font-weight:700" @endif>{{ $o['text'] }} <span class="muted small">· {{ $fmt($o['score']) }}</span></li>@endforeach
                    </ol>
                @endif
            </details>
        @endforeach
    @endforeach
    @if ($draft)
        <details class="item" open><summary><b>＋ Agregar pregunta</b></summary>
            @include('recruitment._item_form', ['it' => ['id' => null, 'section' => $d['sections'][0]['id'] ?? 'A', 'text' => '', 'critical' => false, 'options' => []]])
        </details>
    @endif
</div>
@endsection
