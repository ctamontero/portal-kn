@extends('layouts.app')
@section('title', 'Elementos y Recorridos FTTH')
@section('content')
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<style>
    .sv-list { display: flex; flex-direction: column; gap: 10px; }
    .sv { border: 1px solid #e0e6f0; border-radius: 10px; padding: 12px 14px; background: #fff; }
    .sv.hl { border-color: #1e88e5; box-shadow: 0 0 0 2px rgba(30,136,229,.25); }
    .sv h3 { margin: 0 0 3px; font-size: 16px; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
    .sv .meta { color: #5b6b85; font-size: 13px; }
    .sv .acts { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 9px; align-items: center; }
    .sv .fmt { font-weight: 700; min-width: 54px; justify-content: center; }
    .sv .tag { background: #e5f5ea; color: #1d7a3c; border-radius: 4px; padding: 1px 8px; font-size: 12px; font-weight: 600; }
    #sv-map { height: 360px; border-radius: 10px; margin-top: 10px; border: 1px solid #e0e6f0; }
    .sv-folder { font-size: 26px; }
</style>
<div class="head"><div><h1><span class="sv-folder">📁</span> Elementos y Recorridos FTTH</h1>
    <p class="muted">Recorridos grabados en campo con la app (Mapeo de elementos FTTH): ruta GPS, mangas, cajas NAP, postes y demás elementos, con sus archivos KMZ, KML, CSV y PDF guardados en el servidor.</p></div>
<div style="display:flex;gap:8px;flex-wrap:wrap">
    @if ($inApp && $canMap)<a class="btn" href="{{ route('ftth.surveys.mapeo') }}" style="background:#c62828">⏺ Mapeo de elementos FTTH</a>@endif
    @if ($canSeeMap)<a class="btn ghost" href="{{ route('ftth.map') }}">‹ Mapa FTTH</a>@endif
</div></div>

<form method="get" class="card" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
    <input type="search" name="q" value="{{ $q }}" placeholder="Buscar por nombre del recorrido o del técnico" style="flex:1;min-width:200px" maxlength="100">
    <button class="btn sm" type="submit">Buscar</button>
    @if ($q !== '')<a class="btn ghost sm" href="{{ route('ftth.surveys.index') }}">Ver todos</a>@endif
</form>

@if ($surveys->isEmpty())
    <div class="card muted">Todavía no hay recorridos guardados. Se graban desde la app Kamsys Agents → Mapa FTTH → <b>Mapeo de elementos FTTH</b>.</div>
@else
    <div class="sv-list">
    @foreach ($surveys as $s)
        @php($formats = array_unique(array_merge($s->formats(), ['kml', 'csv'])))
        <div class="sv" id="r{{ $s->id }}">
            <h3>{{ $s->name }} @if ($s->imported_at)<span class="tag">Agregado a la red {{ $s->imported_at->format('d/m/Y') }}</span>@endif</h3>
            <div class="meta">
                {{ $s->user?->name ?? 'Usuario eliminado' }} · {{ ($s->finished_at ?? $s->created_at)->format('d/m/Y h:i A') }} · {{ $s->durationLabel() }}
                · {{ number_format($s->distance_m) }} m · {{ $s->itemSummary() }}
            </div>
            @if ($s->notes)<div class="small" style="margin-top:5px">{{ $s->notes }}</div>@endif
            <div class="acts">
                @foreach (['kmz', 'kml', 'csv', 'pdf'] as $f)
                    @if (in_array($f, $formats, true))
                        <a class="btn ghost sm fmt" data-dl data-name="{{ $s->fileBase() }}.{{ $f }}" data-mime="{{ \App\Models\FtthSurvey::FORMATS[$f] }}"
                           href="{{ route('ftth.surveys.download', [$s, $f]) }}">⤓ {{ strtoupper($f) }}</a>
                    @endif
                @endforeach
                <button type="button" class="btn ghost sm" data-show="{{ route('ftth.surveys.show', $s) }}" data-id="{{ $s->id }}">🗺 Ver en el mapa</button>
                @if ($canManage && ! $s->imported_at && $s->element_count)
                    <form method="post" action="{{ route('ftth.surveys.import', $s) }}" onsubmit="return confirm('¿Agregar los {{ $s->element_count }} elemento(s) de este recorrido a la red documentada?')">@csrf
                        <button class="btn sm" type="submit">Agregar a la red</button></form>
                @endif
                @if ($canManage || (int) $s->user_id === (int) $me)
                    <form method="post" action="{{ route('ftth.surveys.destroy', $s) }}" onsubmit="return confirm('¿Eliminar el recorrido «{{ addslashes($s->name) }}» y sus archivos?')">@csrf @method('DELETE')
                        <button class="btn ghost sm" type="submit" style="color:#b71c1c">Eliminar</button></form>
                @endif
            </div>
        </div>
    @endforeach
    </div>
    <div style="margin-top:12px">{{ $surveys->links() }}</div>
@endif
<div id="sv-map" hidden></div>
<div id="sv-toast" style="position:fixed;left:50%;bottom:20px;transform:translateX(-50%);background:#13284b;color:#fff;padding:10px 14px;border-radius:8px;display:none;z-index:2000;font-size:13px"></div>
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script>
(function () {
    'use strict';
    var center = [{{ (float) $settings->center_lat }}, {{ (float) $settings->center_lng }}];
    function toast(m) { var t = document.getElementById('sv-toast'); t.textContent = m; t.style.display = 'block'; clearTimeout(t._h); t._h = setTimeout(function () { t.style.display = 'none'; }, 4000); }
    // resaltar el que se acaba de guardar
    if (location.hash) { var el = document.querySelector(location.hash); if (el) { el.classList.add('hl'); el.scrollIntoView({ block: 'center' }); } }
    // en la app, las descargas pasan por el puente (Descargas/Kamsys + Compartir)
    document.querySelectorAll('[data-dl]').forEach(function (a) {
        a.addEventListener('click', function (ev) {
            if (!window.KamsysAgent || !window.KamsysAgent.saveFile) { return; }
            ev.preventDefault();
            toast('Descargando ' + a.getAttribute('data-name') + '…');
            fetch(a.href, { credentials: 'same-origin' }).then(function (r) { if (!r.ok) { throw new Error(); } return r.arrayBuffer(); }).then(function (buf) {
                var b = new Uint8Array(buf), s = '';
                for (var i = 0; i < b.length; i += 0x8000) { s += String.fromCharCode.apply(null, b.subarray(i, i + 0x8000)); }
                window.KamsysAgent.saveFile(a.getAttribute('data-name'), a.getAttribute('data-mime'), btoa(s));
            }).catch(function () { toast('No se pudo descargar el archivo.'); });
        });
    });
    // vista en el mapa
    var box = document.getElementById('sv-map'), map = null, layer = null, open = null;
    var ABBR = { poste: 'P', nap: 'NAP', mufa: 'M', distribucion: 'CD', splitter: 'SP', reserva: 'R', registro: 'RG', odf: 'ODF', cliente: 'C', otro: '?' };
    document.querySelectorAll('[data-show]').forEach(function (b) {
        b.addEventListener('click', function () {
            var card = document.getElementById('r' + b.getAttribute('data-id'));
            if (open === card) { box.hidden = true; open = null; return; }
            card.appendChild(box); box.hidden = false; open = card;
            if (!map) {
                map = L.map(box, { zoomControl: true }).setView(center, 16);
                L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 20, maxNativeZoom: 19, attribution: '© Esri' }).addTo(map);
                layer = L.featureGroup().addTo(map);
            }
            setTimeout(function () { map.invalidateSize(); }, 50);
            fetch(b.getAttribute('data-show'), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).then(function (d) {
                layer.clearLayers();
                if (d.track.length > 1) { L.polyline(d.track.map(function (p) { return [p[0], p[1]]; }), { color: '#ff1744', weight: 4 }).addTo(layer); }
                d.items.forEach(function (it) {
                    var t = d.types[it.type] || { color: '#607d8b', label: it.type };
                    L.marker([it.lat, it.lng], { icon: L.divIcon({ className: '', iconSize: [26, 26], iconAnchor: [13, 13],
                        html: '<div style="width:26px;height:26px;border-radius:50%;background:' + t.color + ';color:#fff;font:700 9px/22px Arial;text-align:center;border:2px solid #fff;box-shadow:0 1px 3px rgba(0,0,0,.5)">' + (ABBR[it.type] || '?') + '</div>' }) })
                        .bindTooltip((it.code || t.label) + ' · ' + t.label).addTo(layer);
                });
                if (layer.getLayers().length) { map.fitBounds(layer.getBounds().pad(0.2), { maxZoom: 19 }); }
            });
        });
    });
})();
</script>
@endsection
