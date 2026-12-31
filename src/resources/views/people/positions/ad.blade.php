@extends('layouts.app')
@section('title', 'Anuncio · '.$position->name)
@section('content')
@php($ad = $rec['ad'] ?? [])
<style>
    .ad{max-width:720px;margin:0 auto;font-size:15px;line-height:1.5}.ad h2{margin:0 0 8px}.ad ul{margin:4px 0 10px;padding-left:20px}
    @media print{.noprint,nav,aside,header{display:none!important}.card{box-shadow:none;border:0}}
</style>
<div class="head noprint"><div><h1>Anuncio de la vacante</h1><p class="muted">{{ $position->name }} · solo el texto publicable (sin notas internas).</p></div>
    <div style="display:flex;gap:8px">
        <a class="btn ghost" href="{{ route('people.positions.show', $position) }}#reclutamiento">Volver al perfil</a>
        <button class="btn ghost" type="button" onclick="navigator.clipboard.writeText(document.getElementById('ad-text').innerText).then(()=>this.textContent='✓ Copiado')">📋 Copiar texto</button>
        <button class="btn" type="button" onclick="window.print()">🖨 Imprimir / PDF</button></div></div>

@if ($pending)
    <div class="alert warn noprint">Falta completar antes de publicar: <b>{{ implode(' · ', $pending) }}</b>. Corríjalo en el JSON del perfil y vuelva a cargarlo.</div>
@endif

<div class="card ad" id="ad-text">
    @if (! empty($ad['headline']))<h2>{{ $ad['headline'] }}</h2>@endif
    @if (! empty($ad['intro']))<p>{{ $ad['intro'] }}</p>@endif
    @if (! empty($ad['highlight']))<p><b>{{ $ad['highlight'] }}</b></p>@endif
    @if (! empty($ad['what']))<p><b>Qué harás:</b> {{ $ad['what'] }}</p>@endif
    @if (! empty($ad['looking_for']))<p style="margin-bottom:0"><b>Lo que buscamos:</b></p><ul>@foreach ($ad['looking_for'] as $x)<li>{{ $x }}</li>@endforeach</ul>@endif
    @if (! empty($ad['offer']))<p style="margin-bottom:0"><b>Lo que ofrecemos:</b></p><ul>@foreach ($ad['offer'] as $x)<li>{{ $x }}</li>@endforeach</ul>@endif
    @if (! empty($ad['how_to_apply']))<p><b>Cómo aplicar:</b> {{ $ad['how_to_apply'] }}</p>@endif
    @if (! empty($ad['footer']))<p class="small"><i>{{ $ad['footer'] }}</i></p>@endif
</div>
@endsection
