@extends('layouts.app')
@section('title', 'Reporte FTTH n.º '.$report->id)
@section('content')
@php($e = $report->element)
@php($pending = $report->status === 'pending')
@php($states = \App\Models\FtthNapCheck::STATES)
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<div class="head">
    <div><h1>Reporte FTTH n.º {{ $report->id }} · {{ \App\Models\FtthReport::KINDS[$report->kind] }}</h1>
        <p class="muted">{{ $report->reporterName() }} · {{ $report->created_at?->format('d/m/Y h:i A') }}
            · <span @class(['badge', 'warn' => $pending, 'ok' => $report->status === 'approved', 'off' => $report->status === 'rejected'])>{{ \App\Models\FtthReport::STATUSES[$report->status] }}</span>
            @if ($report->reviewer) por {{ $report->reviewer->name }} el {{ $report->reviewed_at?->format('d/m/Y h:i A') }}@endif</p></div>
    <a class="btn ghost" href="{{ route('ftth.reports') }}">← Reportes</a>
</div>
@error('report')<div class="alert bad">{{ $message }}</div>@enderror
@if ($report->review_note)<div class="alert {{ $report->status === 'rejected' ? 'bad' : 'ok' }}">{{ $report->review_note }}</div>@endif
@if ($report->result)<p><a class="btn ghost sm" href="{{ route('ftth.elements.show', $report->result) }}">Ver {{ $report->result->label() }} en el mapa FTTH</a></p>@endif

<div class="grid g2">
    <div class="card">
        <h2 style="margin-top:0">Lo que reportó el técnico</h2>
        <table>
            <tr><th>NAP</th><td>{{ $report->nap_name ?: '—' }} @if ($e)<span class="muted small">(registrada: {{ $e->label() }})</span>@endif</td></tr>
            <tr><th>Ubicación GPS</th><td>{{ $report->latitude !== null ? number_format($report->latitude, 6).', '.number_format($report->longitude, 6) : '—' }}
                @if ($report->gps_accuracy_m !== null)<span @class(['small', 'muted' => $report->gps_accuracy_m <= 20]) @style(['color:var(--bad)' => $report->gps_accuracy_m > 20])>± {{ $report->gps_accuracy_m }} m</span>@endif
                @if ($e && $report->latitude !== null && $e->latitude !== null)
                    @php($moved = (int) round(6371000 * 2 * asin(sqrt(sin(deg2rad($report->latitude - $e->latitude) / 2) ** 2 + cos(deg2rad($e->latitude)) * cos(deg2rad($report->latitude)) * sin(deg2rad($report->longitude - $e->longitude) / 2) ** 2))))
                    <span class="small {{ $moved > 15 ? '' : 'muted' }}">· a {{ $moved }} m de la registrada</span>
                @endif</td></tr>
            <tr><th>Puertos</th><td>{{ $report->free_ports ?? '—' }} libre(s){{ $report->total_ports ? ' de '.$report->total_ports : '' }}
                @if ($e)<span class="muted small">(registrada: {{ $e->freePorts() }} libre(s) de {{ $e->total_ports }})</span>@endif</td></tr>
            @if ($report->splitter)<tr><th>Splitter</th><td>{{ $report->splitter }}</td></tr>@endif
            <tr><th>Daños</th><td>{{ $report->isDamaged() ? $report->damageLabel() : 'Ninguno' }}{{ $report->damage_notes ? ' · '.$report->damage_notes : '' }}</td></tr>
            <tr><th>Potencia</th><td>{{ $report->power_dbm !== null ? str_replace('.', ',', (string) $report->power_dbm).' dBm · ' : '' }}{{ \App\Models\FtthReport::POWER_LEVELS[$report->power_level] ?? 'no indicada' }}</td></tr>
            @if ($report->feed_hint)<tr><th>Fibra (según el técnico)</th><td>{{ $report->feed_hint }}</td></tr>@endif
            @if ($report->notes)<tr><th>Observaciones</th><td>{{ $report->notes }}</td></tr>@endif
        </table>
        @if ($report->ports)
            <h3>Puertos uno por uno</h3>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:6px">
                @foreach ($report->ports as $p => $st)
                    @php($reg = collect($registeredPorts)->firstWhere('port', (int) $p))
                    <div style="border:1px solid var(--line);border-radius:8px;padding:6px">
                        <b>Puerto {{ $p }}</b>: <span @style(['color:var(--ok)' => $st === 'free', 'color:var(--bad)' => $st === 'damaged'])>{{ $states[$st] ?? $st }}</span>
                        @if ($reg)<div class="muted small">Portal: {{ $reg['client'] ?: ($reg['unregistered'] ? 'ocupado sin registrar' : ($states[$reg['registered']] ?? $reg['registered'])) }}</div>@endif
                    </div>
                @endforeach
            </div>
        @endif
        @if ($report->photo_path)
            <h3>Foto</h3>
            <a href="{{ route('ftth.reports.photo', $report) }}" target="_blank"><img src="{{ route('ftth.reports.photo', $report) }}" alt="Foto de la caja" style="max-width:100%;border-radius:8px;border:1px solid var(--line)"></a>
        @endif
    </div>

    <div class="card">
        <h2 style="margin-top:0">Ubicación</h2>
        <div id="report-map" style="height:340px;border-radius:10px;border:1px solid var(--line)"
            data-lat="{{ $report->latitude ?? $e?->latitude }}" data-lng="{{ $report->longitude ?? $e?->longitude }}"
            data-reg-lat="{{ $e?->latitude }}" data-reg-lng="{{ $e?->longitude }}" data-editable="{{ $pending ? 1 : 0 }}"></div>
        <p class="muted small">{{ $pending ? 'Arrastre el punto 📍 si la ubicación no es exacta.' : '' }} El círculo azul es donde está registrada en el mapa.</p>
        @if ($near->isNotEmpty())
            <div class="alert warn">Hay NAP registradas cerca:
                @foreach ($near as $n){{ $n->label() }} ({{ $n->distance_m }} m)@if (! $loop->last), @endif @endforeach. Verifique que no sea la misma antes de aprobar.</div>
        @endif

        @if ($pending)
            <h2>Revisar e incorporar al mapa</h2>
            <form method="post" action="{{ route('ftth.reports.approve', $report) }}">
                @csrf @method('PUT')
                <input type="hidden" name="latitude" id="f-lat" value="{{ old('latitude', $report->latitude) }}">
                <input type="hidden" name="longitude" id="f-lng" value="{{ old('longitude', $report->longitude) }}">
                <div class="grid g2">
                    <div class="field"><label>Código de la NAP</label><input name="code" maxlength="60" value="{{ old('code', $report->nap_name ?: $e?->code) }}"></div>
                    <div class="field"><label>Nombre / referencia</label><input name="name" maxlength="120" value="{{ old('name', $e?->name) }}"></div>
                    <div class="field"><label>Puertos en total</label><input type="number" name="total_ports" min="1" max="64" value="{{ old('total_ports', $report->total_ports ?? $e?->total_ports) }}"></div>
                    <div class="field"><label>Splitter</label><input name="splitter" maxlength="20" value="{{ old('splitter', $report->splitter ?? $e?->splitter) }}" placeholder="1x8, 1x16…"></div>
                </div>
                <div class="field"><label>Se conecta desde (fibra, splitter, mufa o NAP)</label>
                    <select name="parent_id"><option value="">— Sin indicar —</option>
                        @foreach ($parents as $p)<option value="{{ $p->id }}" @selected((int) old('parent_id', $e?->parent_id) === $p->id)>{{ \App\Models\FtthElement::TYPES[$p->type] ?? $p->type }} · {{ $p->label() }} · {{ $p->distance_m }} m</option>@endforeach
                    </select></div>
                @if ($report->kind === 'update')
                    <p style="margin:6px 0 4px"><b>Qué aplicar a {{ $e?->label() }}</b></p>
                    @foreach (['name' => 'Código y nombre', 'location' => 'Ubicación', 'ports' => 'Estado de los puertos (los que tienen cliente no se sueltan solos)', 'capacity' => 'Puertos en total y splitter', 'condition' => 'Daños / estado de la caja', 'power' => 'Potencia'] as $k => $label)
                        <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="apply[]" value="{{ $k }}"
                            @checked(in_array($k, old('apply', ['ports', 'condition', 'power']), true)) @disabled($k === 'ports' && ! $report->ports)> {{ $label }}</label>
                    @endforeach
                @endif
                <div class="field" style="margin-top:8px"><label>Nota para el técnico (opcional)</label><input name="review_note" maxlength="500" value="{{ old('review_note') }}"></div>
                <button class="btn" type="submit">✔ Aprobar e incorporar al mapa</button>
            </form>
            <form method="post" action="{{ route('ftth.reports.reject', $report) }}" style="margin-top:12px;display:flex;gap:6px;flex-wrap:wrap">
                @csrf @method('PUT')
                <input name="reason" required minlength="5" maxlength="500" placeholder="Motivo del rechazo" style="flex:1;min-width:220px">
                <button class="btn ghost" type="submit">Rechazar</button>
            </form>
        @endif
    </div>
</div>
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script>
(() => {
    const el = document.getElementById('report-map');
    if (!el || !window.L || !el.dataset.lat) return;
    const lat = parseFloat(el.dataset.lat), lng = parseFloat(el.dataset.lng);
    const map = L.map(el).setView([lat, lng], 18);
    const streets = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, attribution: '© Esri' }).addTo(map);
    const sat = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', { maxZoom: 19, attribution: '© Esri, Maxar' });
    L.control.layers({ 'Calles': streets, 'Satélite': sat }, null, { collapsed: false }).addTo(map);
    if (el.dataset.regLat) L.circleMarker([parseFloat(el.dataset.regLat), parseFloat(el.dataset.regLng)], { radius: 9, color: '#1e88e5', fillOpacity: .4 }).addTo(map).bindTooltip('Registrada');
    const m = L.marker([lat, lng], { draggable: el.dataset.editable === '1', icon: L.divIcon({ className: '', html: '<span style="font-size:30px">📍</span>', iconSize: [30, 30], iconAnchor: [15, 30] }) }).addTo(map).bindTooltip('Reportada');
    m.on('dragend', () => { const p = m.getLatLng(); document.getElementById('f-lat').value = p.lat.toFixed(7); document.getElementById('f-lng').value = p.lng.toFixed(7); });
})();
</script>
@endsection
