@extends('layouts.app')
@section('title', 'Mapa FTTH')
@section('content')
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<div class="head"><div><h1>Mapa FTTH</h1>
    <p class="muted">Red de fibra: OLT, NAP, mufas, rutas y zonas de cobertura.
        @foreach (['nap' => 'NAP', 'cable' => 'rutas', 'cobertura' => 'zonas'] as $t => $l)@if ($counts[$t] ?? 0) {{ $counts[$t] }} {{ $l }} ·@endif @endforeach</p></div>
<div style="display:flex;gap:8px;flex-wrap:wrap">
    {{-- 2.28 · el mapeo con GPS es solo en la app; la carpeta se ve en la app y en la web --}}
    @if (session('kamsys_app') && auth()->user()->hasPermission('ftth.survey'))
        <a class="btn" href="{{ route('ftth.surveys.mapeo') }}" style="background:#c62828">⏺ Mapeo de elementos FTTH</a>
    @endif
    <a class="btn" href="{{ route('ftth.surveys.index') }}">📁 Elementos y Recorridos FTTH</a>
    <a class="btn ghost" href="{{ route('ftth.elements.index') }}">Elementos</a>
    @if (auth()->user()->hasPermission('ftth.import'))<a class="btn ghost" href="{{ route('ftth.settings') }}">Importar y ajustes</a>
        <a class="btn ghost" href="{{ route('ftth.dossier') }}">Expediente INDOTEL</a>@endif
</div></div>

<div class="ftth-wrap">
    <div id="ftth-map" class="ftth-map"></div>
    <aside class="ftth-panel">
        @if ($near)
        <div class="card" id="ftth-near-card">
            <h2>Cajas NAP a {{ $near['radius'] }} m</h2>
            <p class="muted small" style="margin:0 0 6px">Desde la ubicación enviada ({{ number_format($near['lat'], 5) }}, {{ number_format($near['lng'], 5) }}).</p>
            <div id="ftth-near-result" class="small">Buscando…</div>
        </div>
        @endif
        <div class="card">
            <h2>Factibilidad</h2>
            <form id="ftth-feas-form" style="display:flex;gap:6px">
                <input type="text" id="ftth-feas-q" placeholder="Coordenadas, dirección, código Plus, NIC o NAP" style="flex:1" maxlength="160">
                <button class="btn sm" type="submit">Ver</button>
            </form>
            <p class="muted small" style="margin:6px 0 0">Ej.: 18.4525, -69.6123 · 18°27'09"N 69°36'44"W · FQV4+X5 Boca Chica · Calle Duarte, Andrés · o haga clic en el mapa.</p>
            <div id="ftth-feas-found" class="small muted" style="margin-top:4px"></div>
            <div id="ftth-feas-result" class="small" style="margin-top:8px"></div>
        </div>
        <div class="card">
            <h2>Herramientas</h2>
            <div class="ftth-tools">
                <button type="button" class="btn ghost sm on" data-mode="view">Mover</button>
                <button type="button" class="btn ghost sm" data-mode="feasibility">Consultar punto</button>
                @if ($canManage)
                    <button type="button" class="btn ghost sm" data-mode="point">+ Punto</button>
                    <button type="button" class="btn ghost sm" data-mode="line">+ Ruta</button>
                    <button type="button" class="btn ghost sm" data-mode="polygon">+ Zona</button>
                @endif
            </div>
            <div id="ftth-draw" class="small" hidden style="margin-top:8px">
                <span id="ftth-draw-info"></span>
                <div style="display:flex;gap:6px;margin-top:6px">
                    <button type="button" class="btn sm" id="ftth-draw-done">Terminar</button>
                    <button type="button" class="btn ghost sm" id="ftth-draw-undo">Deshacer</button>
                    <button type="button" class="btn ghost sm" id="ftth-draw-cancel">Cancelar</button>
                </div>
            </div>
            <div id="ftth-point" class="small" hidden style="margin-top:8px">
                Tipo: <select id="ftth-point-type">
                    @foreach (\App\Models\FtthElement::TYPES as $k => $v)@if (\App\Models\FtthElement::geometryFor($k) !== 'LineString' && \App\Models\FtthElement::geometryFor($k) !== 'Polygon')<option value="{{ $k }}">{{ $v }}</option>@endif @endforeach
                </select> y toque el mapa.
            </div>
        </div>
        {{-- 2.40 · seccionar la vista --}}
        <div class="card">
            <h2>Ver</h2>
            <div style="display:grid;gap:6px">
                <select id="ftth-view-mode">
                    <option value="all">Todo</option>
                    <option value="hilo">Por hilo (troncal y su hilo)</option>
                    <option value="calle">Por calle</option>
                    <option value="segmento">Por segmento (tramo)</option>
                    <option value="splitter">Por splitter</option>
                    <option value="fase">Por fase (despliegue)</option>
                </select>
                <select id="ftth-view-pick" hidden></select>
                <select id="ftth-view-strand" hidden></select>
            </div>
            <div id="ftth-view-note" class="small muted" style="margin-top:6px"></div>
            <label class="ftth-row small" style="margin-top:8px"><input type="checkbox" id="ftth-view-colors" checked> Hilos con su color (zoom cercano)</label>
            <div id="ftth-fiber-legend" class="small" style="margin-top:6px"></div>
        </div>
        <div class="card">
            <h2>Capas</h2>
            <div id="ftth-layers" class="small"></div>
            <h2 style="margin-top:12px">Tipos</h2>
            <div id="ftth-types" class="small"></div>
            <p class="small muted" style="margin:10px 0 0">NAP: <span class="dot" style="background:#2e7d32"></span> libres
                <span class="dot" style="background:#f9a825"></span> pocos <span class="dot" style="background:#c62828"></span> llena
                <span class="dot" style="background:#90a4ae"></span> sin puertos</p>
        </div>
    </aside>
</div>
@php
    $cfg = [
    'data' => route('ftth.data'), 'feasibility' => route('ftth.feasibility'),
    'show' => route('ftth.elements.show', 0), 'create' => $canManage ? route('ftth.elements.create') : null,
    'center' => [$settings->center_lat, $settings->center_lng], 'zoom' => $settings->zoom, 'focus' => $focus,
    'near' => $near, 'nearUrl' => route('ftth.near'),
];
@endphp
<script id="ftth-config" type="application/json">{!! json_encode($cfg, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES) !!}</script>
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script src="{{ asset('js/ftth-locate.js') }}?v={{ config('portalkn.version') }}"></script>
<script src="{{ asset('js/ftth-symbols.js') }}?v={{ config('portalkn.version') }}"></script>
<script src="{{ asset('js/ftth-map.js') }}?v={{ config('portalkn.version') }}"></script>
@endsection
