@extends('layouts.app')
@section('title', $element->exists ? 'Editar '.$element->label() : 'Nuevo elemento')
@section('content')
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<div class="head"><div><h1>{{ $element->exists ? 'Editar '.$element->label() : 'Nuevo elemento de la red' }}</h1></div>
<a class="btn ghost" href="{{ $element->exists ? route('ftth.elements.show', $element) : route('ftth.map') }}">Volver</a></div>
@php($g = old('geometry', $geometry ?? ($element->exists && $element->geometry_type !== 'Point' ? json_encode($element->geometry) : '')))
<div class="grid g2">
<div class="card">
    <form method="post" action="{{ $element->exists ? route('ftth.elements.update', $element) : route('ftth.elements.store') }}" id="ftth-form">
        @csrf @if ($element->exists) @method('put') @endif
        <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
            <div class="field"><label>Tipo</label><select name="type" id="f-type">
                @foreach (\App\Models\FtthElement::TYPES as $k => $v)<option value="{{ $k }}" data-geometry="{{ \App\Models\FtthElement::geometryFor($k) ?? 'any' }}" @selected(old('type', $element->type) === $k)>{{ $v }}</option>@endforeach
            </select></div>
            <div class="field"><label>Estado</label><select name="status">@foreach (\App\Models\FtthElement::STATUSES as $k => $v)<option value="{{ $k }}" @selected(old('status', $element->status) === $k)>{{ $v }}</option>@endforeach</select></div>
            <div class="field"><label>Código</label><input type="text" name="code" value="{{ old('code', $element->code) }}" maxlength="80" placeholder="NAP-012" style="text-transform:uppercase"></div>
            <div class="field"><label>Nombre</label><input type="text" name="name" value="{{ old('name', $element->name) }}" maxlength="190"></div>
            <div class="field"><label>Capa</label><select name="ftth_layer_id"><option value="">Sin capa</option>
                @foreach ($layers as $l)<option value="{{ $l->id }}" @selected((int) old('ftth_layer_id', $element->ftth_layer_id) === $l->id)>{{ $l->name }}</option>@endforeach</select></div>
            <div class="field"><label>Despliegue</label><select name="ftth_project_id"><option value="">—</option>
                @foreach (\App\Models\FtthProject::orderBy('name')->get() as $pr)<option value="{{ $pr->id }}" @selected((int) old('ftth_project_id', $element->ftth_project_id) === $pr->id)>{{ $pr->label() }}</option>@endforeach</select></div>
            <div class="field"><label>Color (opcional)</label><input type="color" name="color" value="{{ old('color', $element->color ?? \App\Models\FtthElement::COLORS[$element->type] ?? '#008dd4') }}" @if (! old('color', $element->color)) data-default="1" @endif></div>
        </div>
        <div id="f-point" class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
            <div class="field"><label>Latitud</label><input type="text" inputmode="decimal" name="latitude" id="f-lat" value="{{ old('latitude', $element->geometry_type === 'Point' || ! $element->exists ? $element->latitude : '') }}"></div>
            <div class="field"><label>Longitud</label><input type="text" inputmode="decimal" name="longitude" id="f-lng" value="{{ old('longitude', $element->geometry_type === 'Point' || ! $element->exists ? $element->longitude : '') }}"></div>
        </div>
        <input type="hidden" name="geometry" id="f-geometry" value="{{ $g }}">
        <p class="muted small" id="f-shape-note" hidden>Dibuje la ruta o zona en el mapa de la derecha (toque para agregar puntos; arrastre los puntos para moverlos) o impórtela de Google Earth.</p>
        <div id="f-ports" class="grid" style="grid-template-columns:1fr 1fr 1fr 1fr;gap:10px">
            <div class="field"><label>Puertos</label><input type="number" min="0" max="256" name="total_ports" value="{{ old('total_ports', $element->total_ports) }}"></div>
            <div class="field"><label>De reserva</label><input type="number" min="0" max="256" name="reserved_ports" value="{{ old('reserved_ports', $element->reserved_ports ?? 0) }}"></div>
            <div class="field"><label>Splitter</label><input type="text" name="splitter" value="{{ old('splitter', $element->splitter) }}" maxlength="40" placeholder="1x16"></div>
            <div class="field"><label>Alcance (m)</label><input type="number" min="10" max="5000" name="service_radius_m" value="{{ old('service_radius_m', $element->service_radius_m) }}" placeholder="general"></div>
        </div>
        {{-- 2.16 · datos técnicos para el expediente del INDOTEL --}}
        <details class="field" open style="border:1px solid var(--line);border-radius:10px;padding:10px">
            <summary><b>Datos técnicos</b> <span class="muted small">(expediente técnico)</span></summary>
            <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px;margin-top:8px">
                <div class="field"><label>Nivel de la red</label><select name="network_level"><option value="">—</option>
                    @foreach (\App\Models\FtthElement::LEVELS as $k => $v)<option value="{{ $k }}" @selected(old('network_level', $element->network_level) === $k)>{{ $v }}</option>@endforeach</select></div>
                <div class="field"><label>Se alimenta de</label><select name="parent_id"><option value="">—</option>
                    @foreach ($parents as $p)<option value="{{ $p->id }}" @selected((int) old('parent_id', $element->parent_id) === $p->id)>{{ \App\Models\FtthElement::TYPES[$p->type] ?? $p->type }} · {{ $p->code ?: $p->name ?: '#'.$p->id }}</option>@endforeach</select></div>
                <div class="field"><label>Marca</label><input name="brand" value="{{ old('brand', $element->brand) }}" maxlength="80"></div>
                <div class="field"><label>Modelo</label><input name="model" value="{{ old('model', $element->model) }}" maxlength="80"></div>
                <div class="field" style="grid-column:1/-1"><label>Ficha técnica (enlace)</label><input type="url" name="datasheet_url" value="{{ old('datasheet_url', $element->datasheet_url) }}" maxlength="300" placeholder="https://…"></div>
                <div class="field f-cable"><label>Tipo de cable</label><select name="cable_type"><option value="">—</option>
                    @foreach (\App\Models\FtthElement::CABLE_TYPES as $k => $v)<option value="{{ $k }}" @selected(old('cable_type', $element->cable_type) === $k)>{{ $v }}</option>@endforeach</select></div>
                <div class="field f-cable"><label>Hilos de fibra</label><input type="number" min="1" max="864" name="fiber_count" value="{{ old('fiber_count', $element->fiber_count) }}" placeholder="12, 24, 48…"></div>
                {{-- 2.40 · troncal (feeder): solo en tramos de nivel «Alimentación / transporte»; toma los hilos de la troncal --}}
                @php($troncales = \App\Models\FtthSetting::current()->feederList())
                <div class="field f-cable"><label>Troncal (feeder)</label><select name="feeder_no"><option value="">—</option>
                    @foreach ($troncales as $t)<option value="{{ $t['no'] }}" @selected((int) old('feeder_no', $element->feeder_no) === $t['no'])>{{ $t['name'] }} · {{ $t['strands'] }} hilos</option>@endforeach</select>
                    <div class="muted small">{{ $troncales ? 'Solo para tramos de nivel troncal; fija los hilos.' : 'Configure las troncales en Ajustes del mapa.' }}</div></div>
                <div class="field f-cable"><label>Reserva / cocas (m)</label><input type="number" min="0" max="5000" name="slack_m" id="f-slack" value="{{ old('slack_m', $element->slack_m) }}"></div>
                <div class="field f-cable"><label>Fibra del tramo</label><div class="small" id="f-length" style="padding-top:8px">{{ $element->length_m ? number_format($element->length_m).' m medidos' : 'se calcula al dibujar' }}</div></div>
                {{-- 2.41 · hilo (color) que alimenta la NAP o el splitter --}}
                @php($hUsed = $element->exists ? (app(\App\Domain\Ftth\FtthService::class)->strandSiblings($element) ?? collect())->keyBy('strand_no') : collect())
                <div class="field f-strand"><label>Hilo que la alimenta (color)</label><select name="strand_no">
                    <option value="">Automático (el primero libre)</option>
                    @for ($h = 1; $h <= 24; $h++)
                        @php($hc = \App\Models\FtthElement::fiberColor($h))
                        <option value="{{ $h }}" @selected((int) old('strand_no', $element->strand_no) === $h) @disabled($hUsed->has($h))>Hilo {{ $h }} · {{ $hc[0] }}{{ $h > 12 ? ' (tubo 2)' : '' }}{{ $hUsed->has($h) ? ' — lo usa '.$hUsed[$h]->label() : '' }}</option>
                    @endfor</select>
                    <div class="muted small">Entre las cajas que cuelgan del mismo elemento (o del mismo despliegue) no se repite.</div></div>
                <div class="field f-box"><label>Montaje</label><select name="mounting"><option value="">—</option>
                    @foreach (\App\Models\FtthElement::MOUNTINGS as $k => $v)<option value="{{ $k }}" @selected(old('mounting', $element->mounting) === $k)>{{ $v }}</option>@endforeach</select></div>
                <div class="field f-box"><label>Fecha de instalación</label><input type="date" name="installed_at" value="{{ old('installed_at', $element->installed_at?->toDateString()) }}" max="{{ today()->toDateString() }}"></div>
                <div class="field f-splice"><label>Capacidad de empalmes</label><input type="number" min="0" max="1000" name="splice_capacity" value="{{ old('splice_capacity', $element->splice_capacity) }}"></div>
                <div class="field f-splice"><label>Empalmes hechos</label><input type="number" min="0" max="1000" name="splices_used" value="{{ old('splices_used', $element->splices_used) }}"></div>
            </div>
        </details>
        <div class="grid" style="grid-template-columns:2fr 1fr;gap:10px">
            <div class="field"><label>Dirección o referencia</label><input type="text" name="address" value="{{ old('address', $element->address) }}" maxlength="500"></div>
            <div class="field"><label>Calle</label><input type="text" name="street" value="{{ old('street', $element->street) }}" maxlength="160" placeholder="si se deja vacía, sale de la dirección"></div>
        </div>
        <div class="field"><label>Notas</label><textarea name="notes" rows="3">{{ old('notes', $element->notes) }}</textarea></div>
        <button class="btn" type="submit">Guardar</button>
    </form>
</div>
<div class="card">
    <h2>Ubicación</h2>
    <p class="muted small" id="f-map-help">Toque el mapa o arrastre el marcador para ubicar el punto.</p>
    <p class="muted small" id="f-shape-help">Rutas y zonas: toque el mapa para agregar puntos al final, arrastre un punto para moverlo y use clic derecho (o mantener pulsado) para quitarlo.</p>
    <div id="f-map" style="height:420px;border-radius:10px"></div>
</div>
</div>
@php($s = \App\Models\FtthSetting::current())
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script>
(function () {
    var type = document.getElementById('f-type'), lat = document.getElementById('f-lat'), lng = document.getElementById('f-lng');
    var geom = document.getElementById('f-geometry');
    var colors = @json(\App\Models\FtthElement::COLORS);
    var color = document.querySelector('input[name=color]');
    function geometryOf() { return type.options[type.selectedIndex].getAttribute('data-geometry'); }
    function sync() {
        var g = geometryOf();
        var shape = g === 'LineString' || g === 'Polygon';
        document.getElementById('f-point').hidden = shape;
        document.getElementById('f-shape-note').hidden = !shape || geom.value !== '';
        document.getElementById('f-ports').hidden = !(type.value === 'nap' || type.value === 'splitter' || type.value === 'olt' || type.value === 'distribucion');
        document.querySelectorAll('.f-cable').forEach(function (el) { el.hidden = g !== 'LineString'; });
        document.querySelectorAll('.f-box').forEach(function (el) { el.hidden = g === 'LineString' || g === 'Polygon'; });
        document.querySelectorAll('.f-strand').forEach(function (el) { el.hidden = !(type.value === 'nap' || type.value === 'splitter'); });
        document.querySelectorAll('.f-splice').forEach(function (el) { el.hidden = !(type.value === 'mufa' || type.value === 'distribucion' || type.value === 'olt'); });
        if (window.ftthEditShape) { window.ftthEditShape(g); }
        document.getElementById('f-map-help').hidden = shape;
        document.getElementById('f-shape-help').hidden = !shape;
        if (color.getAttribute('data-default')) { color.value = colors[type.value] || '#008dd4'; }
    }
    color.addEventListener('input', function () { color.removeAttribute('data-default'); });
    document.getElementById('ftth-form').addEventListener('submit', function () { if (color.getAttribute('data-default')) { color.disabled = true; } });
    type.addEventListener('change', sync);
    sync();
    if (!window.L) { return; }
    var start = (lat.value && lng.value) ? [parseFloat(lat.value), parseFloat(lng.value)] : [{{ $s->center_lat }}, {{ $s->center_lng }}];
    var map = L.map('f-map').setView(start, lat.value ? 18 : {{ $s->zoom }});
    L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', { maxZoom: 20, maxNativeZoom: 19, attribution: 'Calles © Esri', referrerPolicy: 'strict-origin-when-cross-origin' }).addTo(map);
    var shape = null, vertices = L.layerGroup().addTo(map), pts = [], kind = null;
    try {
        var g = geom.value ? JSON.parse(geom.value) : null;
        if (g && g.length) {
            kind = Array.isArray(g[0][0]) ? 'Polygon' : 'LineString';
            pts = kind === 'Polygon' ? g[0].slice() : g.slice();
            if (kind === 'Polygon' && pts.length > 3 && pts[0][0] === pts[pts.length - 1][0] && pts[0][1] === pts[pts.length - 1][1]) { pts.pop(); }
        }
    } catch (e) { /* geometría vacía */ }
    // 2.16 · edición de rutas y zonas en el mapa: tocar agrega un punto, arrastrar lo mueve, clic derecho lo quita
    function meters(a, b) {
        var r = 6371000, dLa = (b[0] - a[0]) * Math.PI / 180, dLn = (b[1] - a[1]) * Math.PI / 180;
        var h = Math.sin(dLa / 2) * Math.sin(dLa / 2) + Math.cos(a[0] * Math.PI / 180) * Math.cos(b[0] * Math.PI / 180) * Math.sin(dLn / 2) * Math.sin(dLn / 2);
        return 2 * r * Math.asin(Math.min(1, Math.sqrt(h)));
    }
    function r7(v) { return Math.round(v * 1e7) / 1e7; }
    function draw() {
        if (shape) { map.removeLayer(shape); shape = null; }
        vertices.clearLayers();
        if (!kind || !pts.length) { geom.value = ''; return; }
        shape = (kind === 'Polygon' && pts.length > 2 ? L.polygon(pts, { color: '#e53935' }) : L.polyline(pts, { color: '#e53935', weight: 4 })).addTo(map);
        pts.forEach(function (p, i) {
            var v = L.circleMarker(p, { radius: 6, color: '#fff', weight: 2, fillColor: '#e53935', fillOpacity: 1, bubblingMouseEvents: false }).addTo(vertices);
            var m = L.marker(p, { draggable: true, opacity: 0 }).addTo(vertices);
            m.on('drag', function () { var q = m.getLatLng(); pts[i] = [r7(q.lat), r7(q.lng)]; v.setLatLng(q); shape.setLatLngs(pts); });
            m.on('dragend', draw);
            m.on('contextmenu', function () { pts.splice(i, 1); draw(); });
        });
        geom.value = JSON.stringify(kind === 'Polygon' ? [pts.concat([pts[0]])] : pts);
        document.getElementById('f-shape-note').hidden = true;
        if (kind === 'LineString') {
            var len = 0;
            for (var i = 1; i < pts.length; i++) { len += meters(pts[i - 1], pts[i]); }
            var slack = parseInt(document.getElementById('f-slack').value || '0', 10) || 0;
            document.getElementById('f-length').textContent = Math.round(len).toLocaleString('es-DO') + ' m medidos + ' + slack + ' m de reserva = ' + Math.round(len + slack).toLocaleString('es-DO') + ' m de cable';
        }
    }
    window.ftthEditShape = function (g) {
        if ((g === 'LineString' || g === 'Polygon') && kind !== g) { kind = g; draw(); }
    };
    document.getElementById('f-slack').addEventListener('input', draw);
    window.ftthEditShape(geometryOf());
    draw();
    if (shape) { map.fitBounds(shape.getBounds(), { maxZoom: 18 }); }
    var marker = null;
    function place(p) {
        if (!marker) {
            marker = L.marker(p, { draggable: true }).addTo(map);
            marker.on('dragend', function () { var q = marker.getLatLng(); set([q.lat, q.lng]); });
        } else { marker.setLatLng(p); }
    }
    function set(p) {
        lat.value = (Math.round(p[0] * 1e7) / 1e7).toString();
        lng.value = (Math.round(p[1] * 1e7) / 1e7).toString();
        place(p);
    }
    if (lat.value && lng.value && !shape) { place(start); }
    map.on('click', function (ev) {
        if (!document.getElementById('f-point').hidden) { set([ev.latlng.lat, ev.latlng.lng]); return; }
        if (kind) { pts.push([r7(ev.latlng.lat), r7(ev.latlng.lng)]); draw(); }
    });
})();
</script>
@endsection
