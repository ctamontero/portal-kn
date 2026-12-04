@extends('layouts.app')
@section('title', $project ? $project->label() : 'Toda la red')
@section('content')
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<style>
    #doc-map { height: 420px; border-radius: 10px; }
    .doc-diagram { overflow: auto; border: 1px solid var(--line, #dde3ee); border-radius: 10px; background: #fafbfd; padding: 8px; }
    .doc-pin { width: 22px; height: 22px; border-radius: 50%; border: 2px solid #fff; box-shadow: 0 1px 3px rgba(0,0,0,.45); }
    @media print { .no-print, nav, aside, .side, header { display: none !important; } .card { break-inside: avoid; } }
</style>
<div class="head">
    <div><h1>{{ $project ? $project->label() : 'Toda la red' }}</h1>
        <p class="muted">@if ($project){{ $project->statusLabel() }}@if ($project->zone) · {{ $project->zone }}@endif @if ($project->started_on) · desde {{ $project->started_on->format('d/m/Y') }}@endif @if ($project->finished_on) hasta {{ $project->finished_on->format('d/m/Y') }}@endif
            @else Todos los elementos registrados, de cualquier despliegue. @endif</p></div>
    <div class="no-print" style="display:flex;gap:8px;flex-wrap:wrap">
        @if ($canManage)<a class="btn" href="{{ route('ftth.register') }}">+ Registrar</a>@endif
        <button class="btn ghost" type="button" onclick="window.print()">Imprimir / PDF</button>
        <a class="btn ghost" href="{{ route('ftth.dashboard') }}#documentos">Volver</a>
    </div>
</div>

@if ($project && $canManage)
    <details class="card no-print"><summary><b>Editar despliegue</b></summary>
        <form method="post" action="{{ route('ftth.projects.update', $project) }}" class="grid" style="grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px;align-items:end;margin-top:10px">
            @csrf @method('put')
            <div class="field" style="margin:0"><label>Código</label><input name="code" maxlength="40" value="{{ old('code', $project->code) }}"></div>
            <div class="field" style="margin:0"><label>Nombre</label><input name="name" maxlength="190" required value="{{ old('name', $project->name) }}"></div>
            <div class="field" style="margin:0"><label>Zona</label><input name="zone" maxlength="190" value="{{ old('zone', $project->zone) }}"></div>
            <div class="field" style="margin:0"><label>Estado</label><select name="status">@foreach (\App\Models\FtthProject::STATUSES as $k => $v)<option value="{{ $k }}" @selected($project->status === $k)>{{ $v }}</option>@endforeach</select></div>
            <div class="field" style="margin:0"><label>Inicio</label><input type="date" name="started_on" value="{{ $project->started_on?->toDateString() }}"></div>
            <div class="field" style="margin:0"><label>Fin</label><input type="date" name="finished_on" value="{{ $project->finished_on?->toDateString() }}"></div>
            <div class="field" style="margin:0;grid-column:1/-1"><label>Notas</label><textarea name="notes" rows="2" maxlength="5000">{{ old('notes', $project->notes) }}</textarea></div>
            <button class="btn" type="submit">Guardar</button>
        </form>
    </details>
@endif
@if ($project?->notes)<div class="card"><p style="white-space:pre-line;margin:0">{{ $project->notes }}</p></div>@endif

@include('ftth.docs._summary', ['summary' => $summary])

<div class="card">
    <h2>Mapa</h2>
    @if ($elements->isEmpty())
        <p class="muted">Sin elementos todavía.</p>
    @else
        <div id="doc-map"></div>
    @endif
</div>

<div class="card">
    <h2 style="display:flex;justify-content:space-between;align-items:center">Diagrama de la red
        @if ($diagram)<a class="btn ghost sm no-print" href="{{ route('ftth.docs.diagram', $project?->id ?? 'red') }}">Descargar SVG</a>@endif</h2>
    @if ($diagram)
        <div class="doc-diagram">{!! $diagram !!}</div>
        <p class="muted small">De la central hacia el cliente. Las líneas de color son las fibras (código · hilos · metros); las punteadas, «se alimenta de».</p>
    @else
        <p class="muted small">Registre la central, ODF, cajas y las fibras entre ellas para ver el diagrama.</p>
    @endif
</div>

<div class="card" style="padding:0">
    <h2 style="padding:12px 14px 0">Materiales</h2>
    <table>
        <tr><th>Material</th><th>Marca / modelo</th><th>Detalle</th><th style="text-align:right">Cantidad</th></tr>
        @forelse ($materials as $m)
            <tr><td>{{ $m['item'] }}</td><td>{{ $m['model'] }}</td><td class="small">{{ $m['detail'] }}</td>
                <td style="text-align:right"><b>{{ number_format($m['qty']) }}</b> {{ $m['unit'] }}</td></tr>
        @empty
            <tr><td colspan="4" class="muted">—</td></tr>
        @endforelse
    </table>
</div>

<div class="card" style="padding:0">
    <h2 style="padding:12px 14px 0">Elementos · {{ $elements->count() }}</h2>
    @if (! $project && $canManage)
        <form method="post" id="assign" class="no-print" style="padding:0 14px;display:flex;gap:8px;flex-wrap:wrap;align-items:center"
              onsubmit="this.action=this.querySelector('select').value; return !!this.querySelector('select').value">
            @csrf @method('put')
            <span class="small">Pasar los marcados a:</span>
            <select><option value="">Elija despliegue</option>@foreach (\App\Models\FtthProject::orderBy('name')->get() as $p)<option value="{{ route('ftth.projects.assign', $p) }}">{{ $p->label() }}</option>@endforeach</select>
            <button class="btn ghost sm" type="submit">Pasar</button>
        </form>
    @endif
    <table>
        <tr>@if (! $project && $canManage)<th class="no-print"></th>@endif<th>Elemento</th><th>Tipo</th><th>Detalle</th><th>Ubicación / recorrido</th><th>Fotos</th>@if (! $project)<th>Despliegue</th>@endif</tr>
        @foreach ($elements->sortBy(fn ($e) => array_search($e->type, array_keys(\App\Models\FtthElement::TYPES))) as $e)
            <tr>
                @if (! $project && $canManage)<td class="no-print"><input type="checkbox" name="elements[]" value="{{ $e->id }}" form="assign"></td>@endif
                <td><a href="{{ route('ftth.elements.show', $e) }}">{{ $e->label() }}</a></td>
                <td class="small">{{ $e->typeLabel() }}</td>
                <td class="small">
                    @if ($e->isCable()){{ $e->fiber_count ? $e->fiber_count.' hilos · ' : '' }}{{ number_format($e->cableMeters()) }} m{{ $e->cable_type ? ' · '.(\App\Models\FtthElement::CABLE_TYPES[$e->cable_type] ?? '') : '' }}{{ $e->poles ? ' · '.count($e->poles).' postes' : '' }}
                    @elseif ($e->total_ports){{ $e->usedPorts() }}/{{ $e->total_ports }} puertos{{ $e->splitter ? ' · '.$e->splitter : '' }}
                    @elseif ($e->splices_count){{ $e->splices_count }} empalmes
                    @else — @endif
                </td>
                <td class="small mono">@if ($e->geometry_type === 'Point'){{ number_format((float) $e->latitude, 6) }}, {{ number_format((float) $e->longitude, 6) }}@if ($e->captured_with === 'gps') <span class="muted">GPS{{ $e->gps_accuracy_m !== null ? ' ±'.$e->gps_accuracy_m.' m' : '' }}</span>@endif
                    @elseif ($e->isCable()){{ $e->fromElement?->label() ?? '?' }} → {{ $e->toElement?->label() ?? '?' }}
                    @else — @endif</td>
                <td>{{ $e->photos_count ?: '' }}</td>
                @if (! $project)<td class="small">{{ $e->project?->label() ?? '—' }}</td>@endif
            </tr>
        @endforeach
    </table>
</div>

@if ($elements->isNotEmpty())
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script type="application/json" id="doc-data">@json(['elements' => $mapData, 'show' => $showUrl])</script>
<script>
(function () {
    var d = JSON.parse(document.getElementById('doc-data').textContent);
    var o = { maxZoom: 21, maxNativeZoom: 19, referrerPolicy: 'strict-origin-when-cross-origin' };
    var streets = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', L.extend({ attribution: '© Esri' }, o));
    var sat = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', L.extend({ attribution: '© Esri' }, o));
    var map = L.map('doc-map', { layers: [streets] });
    L.control.layers({ 'Calles': streets, 'Satélite': sat }).addTo(map);
    L.control.scale({ imperial: false }).addTo(map);
    var g = L.featureGroup().addTo(map);
    function esc(s) { return String(s || '').replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    d.elements.forEach(function (e) {
        var l = null;
        if (e.g === 'Point') {
            l = e.t === 'poste' ? L.circleMarker(e.c, { radius: 4, color: '#fff', weight: 1, fillColor: e.k, fillOpacity: 1 })
                : L.marker(e.c, { icon: L.divIcon({ className: '', html: '<div class="doc-pin" style="background:' + e.k + '"></div>', iconSize: [22, 22], iconAnchor: [11, 11] }) });
        } else if (e.g === 'LineString') { l = L.polyline(e.c, { color: e.k, weight: 4 }); }
        else if (e.g === 'Polygon') { l = L.polygon(e.c, { color: e.k, weight: 1, fillOpacity: 0.08 }); }
        if (l) { l.bindPopup('<a href="' + d.show.replace(/\/0$/, '/' + e.id) + '">' + esc(e.n) + '</a>'); g.addLayer(l); }
    });
    if (g.getLayers().length) { map.fitBounds(g.getBounds().pad(0.15), { maxZoom: 18 }); }
})();
</script>
@endif
@endsection
