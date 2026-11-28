@extends('layouts.app')
@section('title', $document->exists ? 'Editar documento' : 'Nuevo documento')
@section('content')
<div class="head"><div><h1>{{ $document->exists ? 'Editar «'.$document->title.'»' : 'Nuevo documento' }}</h1></div>
<a class="btn ghost" href="{{ $document->exists ? route('library.show', $document) : route('library.index') }}">Volver</a></div>
<div class="card" style="max-width:820px">
    <form method="post" enctype="multipart/form-data" action="{{ $document->exists ? route('library.update', $document) : route('library.store') }}">
        @csrf @if ($document->exists) @method('put') @endif
        <div class="field"><label>Título</label><input type="text" name="title" required maxlength="190" value="{{ old('title', $document->title) }}"></div>
        <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
            <div class="field"><label>Código (opcional)</label><input type="text" name="code" maxlength="60" value="{{ old('code', $document->code) }}" placeholder="RIT-06/2025"></div>
            <div class="field"><label>Categoría</label><input type="text" name="category" required maxlength="80" list="lib-cats" value="{{ old('category', $document->category) }}">
                <datalist id="lib-cats">@foreach (\App\Models\LibraryDocument::CATEGORIES as $c)<option value="{{ $c }}">@endforeach</datalist></div>
        </div>
        <div class="field"><label>Descripción (opcional)</label><textarea name="description" rows="3" maxlength="2000">{{ old('description', $document->description) }}</textarea></div>
        <div class="field"><label>¿Quién lo ve?</label>
            @php($aud = old('audience', $document->audience))
            <label class="small"><input type="radio" name="audience" value="all" @checked($aud === 'all')> Todos los usuarios</label>
            <label class="small" style="margin-left:14px"><input type="radio" name="audience" value="roles" @checked($aud === 'roles')> Solo estos roles:</label>
            <div style="display:flex;flex-wrap:wrap;gap:4px 14px;margin-top:6px">
                @foreach ($roles as $r)<label class="small"><input type="checkbox" name="roles[]" value="{{ $r->slug }}" @checked(in_array($r->slug, old('roles', $document->roles ?? []), true))> {{ $r->name }}</label>@endforeach
            </div></div>
        <div class="field"><label><input type="checkbox" name="requires_ack" value="1" @checked(old('requires_ack', $document->requires_ack))> Pedir constancia «Leí y acepto»</label>
            <div class="muted small">Al subir una versión nueva se pide aceptarla otra vez.</div></div>
        <div class="field"><label>{{ $document->exists ? 'Nueva versión del archivo (opcional)' : 'Archivo' }}</label>
            <input type="file" name="file" @if (! $document->exists) required @endif accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png,.txt">
            <div class="muted small">PDF, Word, Excel, PowerPoint o imagen, hasta {{ \App\Domain\Library\LibraryService::MAX_MB }} MB.</div></div>
        <div class="field"><label>Nota de la versión (opcional)</label><input type="text" name="notes" maxlength="500" value="{{ old('notes') }}" placeholder="Qué cambió"></div>
        <button class="btn" type="submit">Guardar</button>
    </form>
</div>
@endsection
