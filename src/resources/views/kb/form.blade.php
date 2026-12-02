@extends('layouts.app')
@section('title', $document->exists ? 'Editar guía' : 'Nueva guía')
@section('content')
@include('kb._style')
@php
    $body = (array) ($document->body ?? []);
    $steps = old('steps', array_values((array) ($body['steps'] ?? [])) ?: [[], [], []]);
    $assets = $document->exists ? $document->assets->keyBy('id') : collect();
    $mistakes = collect((array) ($body['mistakes'] ?? []))->map(fn ($m) => ($m['problem'] ?? '').' | '.($m['fix'] ?? ''))->implode("\n");
@endphp
<div class="head"><div><p class="small muted" style="margin:0"><a href="{{ route('kb.index') }}">KB</a></p>
    <h1>{{ $document->exists ? 'Editar: '.$document->title : 'Nueva guía paso a paso' }}</h1>
    <p class="muted">Cada vez que guarda se publica una versión nueva{{ $document->requires_ack ? ' y el personal debe aceptarla otra vez' : '' }}.</p></div></div>

@if ($errors->any())<div class="alert bad">{{ $errors->first() }}</div>@endif

<form method="post" enctype="multipart/form-data" action="{{ $document->exists ? route('kb.update', $document) : route('kb.store') }}">
    @csrf @if ($document->exists) @method('put') @endif
    <div class="grid g2" style="align-items:start">
        <div class="card">
            <h2>Datos</h2>
            <div class="field"><label>Título</label><input name="title" value="{{ old('title', $document->title) }}" maxlength="190" required></div>
            <div class="grid g2">
                <div class="field"><label>Sección del KB</label><select name="section">
                    @foreach (\App\Models\LibraryDocument::SECTIONS as $k => $s)<option value="{{ $k }}" @selected(old('section', $document->section) === $k)>{{ $s[2] }} {{ $s[0] }}</option>@endforeach</select></div>
                <div class="field"><label>Código</label><input name="code" value="{{ old('code', $document->code) }}" maxlength="60" placeholder="KB-ONU-01"></div>
                <div class="field"><label>Duración aproximada</label><input name="duration" value="{{ old('duration', $body['duration'] ?? '') }}" maxlength="40" placeholder="15 minutos"></div>
                <div class="field"><label>Nivel</label><input name="level" value="{{ old('level', $body['level'] ?? '') }}" maxlength="40" placeholder="Básico · Junior"></div>
                <div class="field"><label>Orden en la sección</label><input type="number" name="sort" min="0" max="999" value="{{ old('sort', $document->sort ?? 0) }}"></div>
            </div>
            <div class="field"><label>Descripción corta (se ve en la lista)</label><textarea name="description" rows="2" maxlength="2000">{{ old('description', $document->description) }}</textarea></div>
            <div class="field"><label>Introducción (para qué sirve y cuándo se usa)</label><textarea name="summary" rows="3" maxlength="2000">{{ old('summary', $body['summary'] ?? '') }}</textarea></div>
            <div class="field"><label>Herramientas y materiales (uno por línea)</label><textarea name="tools" rows="3">{{ old('tools', implode("\n", (array) ($body['tools'] ?? []))) }}</textarea></div>
        </div>
        <div class="card">
            <h2>Quién la ve</h2>
            <div class="field"><label><input type="radio" name="audience" value="all" @checked(old('audience', $document->audience) !== 'roles')> Todo el personal</label>
                <label><input type="radio" name="audience" value="roles" @checked(old('audience', $document->audience) === 'roles')> Solo estos puestos:</label>
                <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:6px">
                    @foreach ($roles as $r)<label class="small"><input type="checkbox" name="roles[]" value="{{ $r->slug }}" @checked(in_array($r->slug, old('roles', (array) $document->roles), true))> {{ $r->name }}</label>@endforeach</div></div>
            <label style="display:flex;gap:8px"><input type="hidden" name="requires_ack" value="0"><input type="checkbox" name="requires_ack" value="1" @checked(old('requires_ack', $document->requires_ack))> Pedir constancia «Leí y acepto» (políticas)</label>
            <h2 style="margin-top:16px">🎬 Video (opcional)</h2>
            @if ($document->hasVideo())<p class="small">{{ $document->video_name }} · {{ $document->humanVideoSize() }}
                <label class="small"><input type="checkbox" name="remove_video" value="1"> Quitar</label></p>@endif
            <input type="file" name="video" accept="video/mp4,video/webm,video/quicktime">
            <p class="small muted">MP4 de hasta {{ \App\Models\LibraryDocument::VIDEO_MB }} MB. Grabe en horizontal y en 720p: se ve bien y pesa poco.</p>
            <h2 style="margin-top:16px">✅ Lista de chequeo (una por línea)</h2>
            <textarea name="checklist" rows="6">{{ old('checklist', implode("\n", (array) ($body['checklist'] ?? []))) }}</textarea>
            <h2 style="margin-top:16px">🧯 Errores comunes</h2>
            <textarea name="mistakes" rows="5" placeholder="Problema | Qué hacer">{{ old('mistakes', $mistakes) }}</textarea>
            <p class="small muted">Uno por línea: <code>Problema | Qué hacer</code></p>
        </div>
    </div>

    <div class="card">
        <div style="display:flex;justify-content:space-between;align-items:center"><h2 style="margin:0">Pasos</h2>
            <button type="button" class="btn ghost sm" onclick="kbAdd()">+ Agregar paso</button></div>
        <div id="kb-steps" style="margin-top:12px">
            @foreach ($steps as $i => $st)
                <div class="kb-edit-step card" style="background:var(--soft)">
                    <div style="display:flex;justify-content:space-between;gap:8px"><b class="kb-num">Paso {{ $i + 1 }}</b>
                        <span><button type="button" class="btn ghost sm" onclick="kbMove(this,-1)">↑</button> <button type="button" class="btn ghost sm" onclick="kbMove(this,1)">↓</button>
                            <button type="button" class="btn ghost sm" onclick="kbDel(this)">Quitar</button></span></div>
                    <div class="field"><label>Título</label><input data-n="title" value="{{ $st['title'] ?? '' }}" maxlength="160"></div>
                    <div class="field"><label>Qué hacer</label><textarea data-n="text" rows="3" maxlength="4000">{{ $st['text'] ?? '' }}</textarea></div>
                    <div class="grid g2">
                        <div class="field"><label>💡 Consejo</label><input data-n="tip" value="{{ $st['tip'] ?? '' }}" maxlength="500"></div>
                        <div class="field"><label>⚠️ Cuidado</label><input data-n="warning" value="{{ $st['warning'] ?? '' }}" maxlength="500"></div>
                    </div>
                    <input type="hidden" data-n="image" value="{{ $st['image'] ?? '' }}">
                    @if (! empty($st['image']) && $assets->has($st['image']))
                        <p class="small"><img src="{{ route('kb.asset', [$document, $st['image']]) }}" alt="" style="max-height:90px;border-radius:6px;vertical-align:middle">
                            <label><input type="checkbox" data-n="remove_image" value="1"> Quitar imagen</label></p>
                    @endif
                    <div class="field" style="margin:0"><label>Imagen, foto o diagrama</label><input type="file" data-f="1" accept="image/*,.svg"></div>
                </div>
            @endforeach
        </div>
    </div>
    <button class="btn" type="submit">{{ $document->exists ? 'Guardar versión nueva' : 'Publicar guía' }}</button>
    <a class="btn ghost" href="{{ $document->exists ? route('kb.guide', $document) : route('kb.index') }}">Cancelar</a>
</form>

<script>
(function () {
    var box = document.getElementById('kb-steps');
    // Renombra los campos según el orden actual: steps[i][campo] y step_images[i].
    function renum() {
        box.querySelectorAll('.kb-edit-step').forEach(function (el, i) {
            el.querySelector('.kb-num').textContent = 'Paso ' + (i + 1);
            el.querySelectorAll('[data-n]').forEach(function (f) { f.name = 'steps[' + i + '][' + f.dataset.n + ']'; });
            el.querySelectorAll('[data-f]').forEach(function (f) { f.name = 'step_images[' + i + ']'; });
        });
    }
    window.kbAdd = function () {
        var first = box.querySelector('.kb-edit-step'), el = first.cloneNode(true);
        el.querySelectorAll('input,textarea').forEach(function (f) { if (f.type === 'checkbox') f.checked = false; else f.value = ''; });
        el.querySelectorAll('img').forEach(function (i) { i.closest('p').remove(); });
        box.appendChild(el); renum();
    };
    window.kbDel = function (b) { if (box.querySelectorAll('.kb-edit-step').length > 1) { b.closest('.kb-edit-step').remove(); renum(); } };
    window.kbMove = function (b, d) {
        var el = b.closest('.kb-edit-step'), sib = d < 0 ? el.previousElementSibling : el.nextElementSibling;
        if (sib) { d < 0 ? box.insertBefore(el, sib) : box.insertBefore(sib, el); renum(); }
    };
    renum();
})();
</script>
@endsection
