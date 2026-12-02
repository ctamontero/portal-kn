@extends('layouts.app')
@section('title', 'KB · Base de conocimiento')
@section('content')
@include('kb._style')
<div class="kb-hero">
    <h1>KB · Base de conocimiento</h1>
    <p>Guías paso a paso, videos, manuales y políticas de Kamsys Network. Cada quien ve lo de su puesto.</p>
    <form method="get" class="kb-search"><input type="search" name="q" value="{{ $q }}" placeholder="Buscar: ONU ZTE F670L, potencia, radioenlace, cierre de caja…" autofocus>
        <button class="btn" type="submit">Buscar</button></form>
</div>

@if ($pending)<div class="alert warn">Tiene {{ $pending }} documento(s) por leer y aceptar.</div>@endif

@if ($results !== null)
    <div class="card"><h2>Resultados para «{{ $q }}» ({{ $results->count() }})</h2>
        <div class="kb-list">@forelse ($results as $d) @include('kb._item', ['d' => $d]) @empty <p class="muted">Nada encontrado. Pruebe con otra palabra.</p> @endforelse</div>
    </div>
@endif

<div class="kb-sections">
    @foreach (\App\Models\LibraryDocument::SECTIONS as $key => [$name, $desc, $icon, $color])
        <a class="kb-sec" style="--c:{{ $color }}" href="{{ route('kb.section', $key) }}">
            <div class="ic">{{ $icon }}</div><h3>{{ $name }}</h3><p>{{ $desc }}</p>
            <span class="n">{{ $counts[$key] ?? 0 }} {{ ($counts[$key] ?? 0) === 1 ? 'recurso' : 'recursos' }} →</span>
        </a>
    @endforeach
</div>

@if ($recent->isNotEmpty())
    <div class="card"><h2>Lo más reciente</h2><div class="kb-list">@foreach ($recent as $d) @include('kb._item', ['d' => $d]) @endforeach</div></div>
@endif

@if ($canManage)
    <div class="card">
        <h2>Gestión del KB</h2>
        <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
            <a class="btn" href="{{ route('kb.create') }}">+ Nueva guía paso a paso</a>
            <a class="btn ghost" href="{{ route('library.create') }}">+ Documento (PDF, Word…)</a>
            <form method="post" action="{{ route('kb.import') }}" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
                @csrf
                <div class="field" style="margin:0"><label>Paquete del KB (.zip)</label><input type="file" name="package" accept=".zip" required></div>
                <label class="small" style="display:flex;gap:6px;align-items:center"><input type="checkbox" name="update" value="1"> Reemplazar las que ya existen</label>
                <button class="btn ghost" type="submit">Cargar paquete</button>
            </form>
        </div>
        @error('package')<div class="alert bad" style="margin-top:10px">{{ $message }}</div>@enderror
        <p class="small muted" style="margin-bottom:0">Un documento de la Biblioteca entra al KB al elegirle una sección en su ficha.</p>
    </div>
@endif
@endsection
