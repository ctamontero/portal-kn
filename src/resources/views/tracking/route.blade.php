@extends('layouts.app')
@section('title', $title)
@section('content')
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
@php($A = \App\Domain\Tracking\RouteAnalyzer::class)
<div class="head"><div><h1>Recorrido · {{ $employee->fullName() }}</h1>
    <p class="muted">Ubicaciones periódicas y de cada paso de orden. Solo lo ve la oficina.</p></div>
    <a class="btn ghost" href="{{ route('people.employees.show', $employee) }}">Volver a la ficha</a></div>

<form method="get" class="card" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end">
    <div class="field" style="margin:0"><label>Desde</label><input type="date" name="fecha" value="{{ $from->toDateString() }}" max="{{ today()->toDateString() }}"></div>
    <div class="field" style="margin:0"><label>Hasta</label><input type="date" name="hasta" value="{{ $to->toDateString() }}" max="{{ today()->toDateString() }}"></div>
    <div class="field" style="margin:0"><label>Parada de al menos</label>
        <select name="parada">@foreach ([3, 5, 10, 15, 20, 30, 45, 60, 90, 120] as $m)<option value="{{ $m }}" @selected($minStop === $m)>{{ $m }} min</option>@endforeach</select></div>
    <button class="btn" type="submit">Ver</button>
    <span class="muted small">Hasta {{ $A::MAX_DAYS }} días seguidos.</span>
    <span style="flex:1"></span>
    @if ($route['points'])
        <a class="btn ghost" href="{{ request()->fullUrlWithQuery(['formato' => 'kml']) }}" title="Un archivo para Google Earth: ruta por hora, paradas y visita guiada">Exportar visita guiada (KML)</a>
        <button class="btn ghost" type="button" id="rv-video">Descargar video</button>
    @endif
</form>

@if (! $route['points'])
    <div class="card muted">No hay ubicaciones de {{ $employee->fullName() }} en esas fechas.</div>
@else
<div class="grid g4">
    <div class="card stat"><b>{{ count($route['stops']) }}</b><span>Paradas de {{ $minStop }} min o más</span></div>
    <div class="card stat"><b>{{ $A::duration($route['stopped_minutes']) }}</b><span>En paradas</span></div>
    <div class="card stat"><b>{{ $A::duration($route['moving_minutes']) }}</b><span>En movimiento o paradas cortas</span></div>
    <div class="card stat"><b>{{ $route['distance_km'] }} km</b><span>Distancia aproximada ({{ count($route['points']) }} puntos)</span></div>
</div>
<div class="grid" style="grid-template-columns:minmax(0,2fr) minmax(260px,1fr);gap:14px;align-items:start">
    <div class="card" style="padding:0;overflow:hidden">
        <div id="rv-map" style="height:560px"></div>
        <div style="display:flex;gap:8px;align-items:center;padding:10px">
            <button class="btn sm" type="button" id="rv-play">▶ Reproducir</button>
            <select id="rv-speed" title="Velocidad"><option value="60">×60</option><option value="300" selected>×300</option><option value="900">×900</option><option value="3600">×3600</option></select>
            <input type="range" id="rv-slider" min="0" max="1000" value="0" style="flex:1">
            <b id="rv-clock" class="mono" style="min-width:110px;text-align:right"></b>
        </div>
    </div>
    <div class="card" style="max-height:640px;overflow:auto">
        <h2>Línea de tiempo</h2>
        <div class="small muted">Inicio {{ \Illuminate\Support\Carbon::parse($route['first'])->format('d/m h:i A') }} · Fin {{ \Illuminate\Support\Carbon::parse($route['last'])->format('d/m h:i A') }}</div>
        @forelse ($route['stops'] as $s)
            <div class="rv-stop" data-n="{{ $s['n'] }}" style="border-top:1px solid var(--line);padding:8px 0;cursor:pointer">
                <b>{{ $s['n'] }}.</b> {{ \Illuminate\Support\Carbon::parse($s['from'])->format('h:i A') }} – {{ \Illuminate\Support\Carbon::parse($s['to'])->format('h:i A') }}
                <span class="badge warn">{{ $A::duration($s['minutes']) }}</span>
                @if (! $to->isSameDay($from))<div class="small muted">{{ \Illuminate\Support\Carbon::parse($s['from'])->format('d/m/Y') }}</div>@endif
                @if ($s['orders'])<div class="small">Órdenes: {{ implode(', ', $s['orders']) }}</div>@endif
                <div class="small"><a href="https://www.google.com/maps/search/?api=1&query={{ $s['lat'] }}%2C{{ $s['lng'] }}" target="_blank" rel="noopener">{{ $s['lat'] }}, {{ $s['lng'] }}</a></div>
            </div>
        @empty
            <p class="muted">Sin paradas de {{ $minStop }} min o más. Pruebe con un mínimo menor.</p>
        @endforelse
    </div>
</div>
<script id="rv-data" type="application/json">{!! json_encode(['points' => $route['points'], 'stops' => $route['stops'], 'title' => $title, 'name' => $employee->fullName(),
    'file' => 'recorrido-'.\Illuminate\Support\Str::slug($employee->fullName()).'-'.$from->format('Ymd')], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) !!}</script>
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script src="{{ asset('js/route-view.js') }}?v=2.15.0"></script>
@endif
{{-- 2.55 · recorrido de hoy en vivo: se actualiza cada minuto --}}
@if ($to->isToday())
<label class="small" style="display:flex;gap:6px;align-items:center;margin-top:10px;font-weight:400">
    <input type="checkbox" id="rv-live" style="width:auto;margin:0" @checked(request()->boolean('vivo'))> En vivo: actualizar el recorrido cada minuto</label>
<script>
(function () {
    var box = document.getElementById('rv-live');
    setInterval(function () {
        if (!box.checked || document.hidden) return;
        var u = new URL(location.href); u.searchParams.set('vivo', '1'); location.replace(u.toString());
    }, 60000);
    box.addEventListener('change', function () { var u = new URL(location.href); if (box.checked) u.searchParams.set('vivo', '1'); else u.searchParams.delete('vivo'); history.replaceState(null, '', u); });
})();
</script>
@endif
@endsection
