@extends('layouts.app')
@section('title', $document->title)
@section('content')
@include('kb._style')
@php
    $sec = $document->sectionInfo();
    $body = (array) $document->body;
    $assets = $document->assets->keyBy('id');
    $steps = $document->steps();
    $checklist = (array) ($body['checklist'] ?? []);
@endphp
<div class="head"><div>
    <p class="small muted" style="margin:0"><a href="{{ route('kb.index') }}">KB</a> › @if ($sec)<a href="{{ route('kb.section', $document->section) }}">{{ $sec[0] }}</a> › @endif{{ $document->code }}</p>
    <h1>{{ $document->title }}</h1>
    <div class="kb-chips">
        <span class="kb-chip">{{ count($steps) }} pasos</span>
        @if (! empty($body['duration']))<span class="kb-chip">⏱ {{ $body['duration'] }}</span>@endif
        @if (! empty($body['level']))<span class="kb-chip">Nivel: {{ $body['level'] }}</span>@endif
        @if ($document->hasVideo())<span class="kb-chip v">🎬 Video</span>@endif
        <span class="kb-chip">Versión {{ $document->version }} · {{ $document->published_at?->format('d/m/Y') }}</span>
    </div>
</div>
<div style="display:flex;gap:8px;flex-wrap:wrap">
    @if ($canManage)<a class="btn" href="{{ route('kb.edit', $document) }}">Editar</a>
        <form method="post" action="{{ route('library.archive', $document) }}">@csrf @method('put')
            <input type="hidden" name="archived" value="{{ $document->status === 'archived' ? 0 : 1 }}">
            <button class="btn ghost" type="submit">{{ $document->status === 'archived' ? 'Publicar de nuevo' : 'Archivar' }}</button></form>@endif
    <button class="btn ghost" type="button" onclick="window.print()">Imprimir</button>
</div></div>

<div class="grid g2" style="align-items:start">
<div>
    @if (! empty($body['summary']) || $document->description)
        <div class="card"><p style="margin:0;white-space:pre-line">{{ $body['summary'] ?? $document->description }}</p>
            @if (! empty($body['tools']))
                <h2 style="margin-top:14px">Lo que necesita</h2>
                <div class="kb-chips">@foreach ($body['tools'] as $t)<span class="kb-chip" style="font-size:12px">🧰 {{ $t }}</span>@endforeach</div>
            @endif
        </div>
    @endif

    @if ($document->hasVideo())
        <div class="card"><h2>🎬 Video</h2>
            <video class="kb-video" controls preload="metadata" playsinline src="{{ route('kb.video', $document) }}"></video>
            <p class="small muted" style="margin-bottom:0">{{ $document->video_name }} · {{ $document->humanVideoSize() }}</p></div>
    @endif

    <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center;gap:10px"><h2 style="margin:0">Paso a paso</h2>
            <span class="small muted"><span id="kb-n">0</span> de {{ count($steps) }} hechos</span></div>
        <div class="kb-progress" style="margin:10px 0 18px"><i id="kb-bar"></i></div>
        <ol class="kb-steps">
            @foreach ($steps as $i => $st)
                <li class="kb-step" data-step="{{ $i }}">
                    <h3><span>{{ $st['title'] ?? 'Paso '.($i + 1) }}</span>
                        <label class="kb-done"><input type="checkbox" class="kb-step-check" data-i="{{ $i }}"> Hecho</label></h3>
                    @if (! empty($st['text']))<div class="txt">{{ $st['text'] }}</div>@endif
                    @if (! empty($st['image']) && $assets->has($st['image']))
                        <img src="{{ route('kb.asset', [$document, $st['image']]) }}" alt="{{ $st['title'] ?? '' }}" loading="lazy" onclick="kbZoom(this.src)">
                    @endif
                    @if (! empty($st['tip']))<div class="kb-tip">💡 {{ $st['tip'] }}</div>@endif
                    @if (! empty($st['warning']))<div class="kb-warn">⚠️ {{ $st['warning'] }}</div>@endif
                </li>
            @endforeach
        </ol>
    </div>
</div>

<div>
    @if ($checklist)
        <div class="card kb-check"><h2>✅ Lista de chequeo</h2>
            @foreach ($checklist as $i => $c)<label><input type="checkbox" class="kb-list-check" data-i="{{ $i }}"> <span>{{ $c }}</span></label>@endforeach
            <button type="button" class="btn ghost sm" style="margin-top:10px" onclick="kbReset()">Empezar de nuevo</button>
        </div>
    @endif

    @if (! empty($body['mistakes']))
        <div class="card"><h2>🧯 Errores comunes</h2>
            <table>@foreach ($body['mistakes'] as $m)<tr><td style="width:45%"><b>{{ $m['problem'] ?? '' }}</b></td><td>{{ $m['fix'] ?? '' }}</td></tr>@endforeach</table>
        </div>
    @endif

    @if ($document->requires_ack && $document->status === 'active' && $document->version)
        <div class="card">
            @if ($ack)
                <p style="margin:0"><span class="badge ok">Leído y aceptado</span> el {{ $ack->acknowledged_at->format('d/m/Y H:i') }} (versión {{ $ack->version }}).</p>
            @else
                <form method="post" action="{{ route('library.ack', $document) }}">@csrf
                    <label style="display:flex;gap:8px;align-items:flex-start;margin-bottom:10px"><input type="checkbox" required style="margin-top:4px">
                        <span>Leí «{{ $document->title }}» (versión {{ $document->version }}) y me comprometo a cumplirlo.</span></label>
                    <button class="btn" type="submit">Leí y acepto</button></form>
            @endif
        </div>
    @endif

    @if ($report)
        @php($done = collect($report)->whereNotNull('ack')->count())
        <div class="card"><h2>Constancias · {{ $done }} de {{ count($report) }}</h2>
            <table>@foreach ($report as $r)<tr><td>{{ $r['user']->label() }}</td><td>@if ($r['ack'])<span class="badge ok">Aceptado</span>@else<span class="badge warn">Pendiente</span>@endif</td></tr>@endforeach</table>
        </div>
    @endif
</div>
</div>

<div class="kb-zoom" id="kb-zoom" onclick="this.style.display='none'"><img alt=""></div>
<script>
(function () {
    // El avance se guarda en este navegador (por guía y versión), para seguir donde se quedó.
    var key = 'kb-{{ $document->id }}-v{{ $document->version }}';
    var st = {};
    try { st = JSON.parse(localStorage.getItem(key) || '{}'); } catch (e) {}
    function save() { try { localStorage.setItem(key, JSON.stringify(st)); } catch (e) {} }
    function paint() {
        var boxes = document.querySelectorAll('.kb-step-check'), n = 0;
        boxes.forEach(function (b) { var on = !!(st.s || {})[b.dataset.i]; b.checked = on; b.closest('.kb-step').classList.toggle('done', on); if (on) n++; });
        document.querySelectorAll('.kb-list-check').forEach(function (b) { b.checked = !!(st.c || {})[b.dataset.i]; });
        document.getElementById('kb-n').textContent = n;
        document.getElementById('kb-bar').style.width = (boxes.length ? Math.round(n * 100 / boxes.length) : 0) + '%';
    }
    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t.classList.contains('kb-step-check')) { st.s = st.s || {}; st.s[t.dataset.i] = t.checked; }
        else if (t.classList.contains('kb-list-check')) { st.c = st.c || {}; st.c[t.dataset.i] = t.checked; }
        else return;
        save(); paint();
    });
    window.kbReset = function () { st = {}; save(); paint(); };
    window.kbZoom = function (src) { var z = document.getElementById('kb-zoom'); z.querySelector('img').src = src; z.style.display = 'flex'; };
    paint();
})();
</script>
@endsection
