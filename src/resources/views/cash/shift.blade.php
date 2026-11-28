@extends('layouts.app')
@section('title', 'Abrir turno')
@section('content')
@php($me = auth()->user())
<div class="head">
    <div>
        <h1>Abrir turno</h1>
        <p class="muted">{{ $date->translatedFormat('l d \d\e F \d\e Y') }}. Hale los ponches del ponchador y pase lista: presente con su hora de entrada, o ausente.
            Si un técnico poncha tarde, o después del pase de lista, le sale un aviso con bandera roja.</p>
    </div>
    <form method="get" style="display:flex;gap:6px"><input type="date" name="fecha" value="{{ $date->toDateString() }}" max="{{ today()->toDateString() }}"><button class="btn ghost sm" type="submit">Ver día</button></form>
</div>

<div class="grid g2">
    <div class="card">
        <h2>1 · Turno</h2>
        @if ($shift)
            <p>Abierto por <b>{{ \App\Models\DailyClosing::fullName($shift->opener) }}</b> a las <b>{{ $shift->opened_at->format('h:i A') }}</b>.</p>
            @if ($shift->roll_taken_at)<p class="small">Pase de lista: {{ $shift->roll_taken_at->format('h:i A') }}.</p>@endif
            @if ($shift->clock_pulled_at)<p class="small muted">Último halado del ponchador: {{ $shift->clock_pulled_at->format('h:i A') }} · {{ $shift->clock_result }}</p>@endif
        @elseif ($isToday)
            <p class="muted">El turno de hoy no se ha abierto.</p>
            <form method="post" action="{{ route('cash.shift.open') }}">@csrf<button class="btn" type="submit">Abrir turno</button></form>
        @else
            <p class="muted">Ese día no se abrió turno en el portal.</p>
        @endif
    </div>
    <div class="card">
        <h2>2 · Ponches del ponchador</h2>
        @if ($isToday)
            @if ($settings->hasClock())
                <form method="post" action="{{ route('cash.shift.pull') }}" style="margin-bottom:10px">
                    @csrf
                    <button class="btn" type="submit">⬇ Halar ponches del ponchador</button>
                    <span class="muted small">{{ $settings->clock_ip }}:{{ $settings->clock_port }} ({{ strtoupper($settings->clock_protocol ?: 'udp') }})</span>
                </form>
            @else
                <p class="small muted">Para halar directo del ponchador, la gerencia pone su IP en Asistencia → Configuración y reloj. Mientras tanto, suba el archivo exportado.</p>
            @endif
            <form method="post" action="{{ route('cash.shift.import') }}" enctype="multipart/form-data" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                @csrf
                <input type="file" name="file" accept=".txt,.csv,.dat,.log" required>
                <button class="btn ghost sm" type="submit">Subir archivo (attlog / CSV)</button>
            </form>
        @endif
        @if ($imports->isNotEmpty())
            <p class="small muted" style="margin-top:8px">Últimas cargas: @foreach ($imports as $i){{ $i->created_at->format('d/m h:i A') }} ({{ $i->imported }} nuevas)@if (! $loop->last) · @endif @endforeach</p>
        @endif
    </div>
</div>

<form method="post" action="{{ route('cash.shift.roll') }}" id="pase">
    @csrf
    <div class="card" style="padding:0">
        <h2 style="padding:12px 14px 0">3 · Pase de lista</h2>
        <table>
            <tr><th>Empleado</th><th>Ponche de hoy</th><th style="width:210px">Asistencia</th><th style="width:120px">Hora de entrada</th><th>Aviso</th></tr>
            @foreach ($employees as $e)
                @php($p = $punches[$e->id] ?? null)
                @php($r = $roll[$e->id] ?? null)
                @php($w = $warnings[$e->id] ?? null)
                <tr>
                    <td>{{ $e->fullName() }} <span class="muted small">{{ $e->position_title }}</span></td>
                    <td class="small">
                        @if ($p)
                            <b>{{ $p->marked_at->format('h:i A') }}</b> · {{ $p->sourceLabel() }}
                            @if ($p->source === 'reloj') <span class="muted">(ponchador de la oficina)</span>
                            @elseif ($p->mapsUrl()) · <a href="{{ $p->mapsUrl() }}" target="_blank" rel="noopener">📍 ubicación</a>@if ($p->distance_m !== null) <span class="muted">a {{ $p->distance_m }} m</span>@endif
                            @elseif ($p->note) <span class="muted">({{ $p->note }})</span>
                            @endif
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                    @if ($r)
                        <td>
                            @if ($r->isPresent())<span class="badge ok">Presente</span>@else<span class="badge bad">Ausente</span>@endif
                            <div class="small muted">{{ \App\Models\DailyClosing::fullName($r->recorder) }}, {{ $r->recorded_at->format('h:i A') }}</div>
                        </td>
                        <td>{{ $r->entry_at?->format('h:i A') ?? '—' }}</td>
                    @elseif (! $isToday)
                        <td class="muted small">Sin pase de lista</td><td></td>
                    @elseif ($me->employee_id === $e->id)
                        <td class="muted small" colspan="2">Su asistencia la registra otra persona.</td>
                    @else
                        <td>
                            <label class="small" style="margin-right:8px"><input type="radio" name="rows[{{ $e->id }}][status]" value="present" data-fill="{{ $e->id }}"> Presente</label>
                            <label class="small" style="margin-right:8px"><input type="radio" name="rows[{{ $e->id }}][status]" value="absent"> Ausente</label>
                            <label class="small muted"><input type="radio" name="rows[{{ $e->id }}][status]" value="" checked> —</label>
                        </td>
                        <td><input type="time" name="rows[{{ $e->id }}][time]" id="hora-{{ $e->id }}" value="{{ old('rows.'.$e->id.'.time', $p?->marked_at->format('H:i')) }}"></td>
                    @endif
                    <td class="small">
                        @if ($w)
                            <span title="{{ \App\Models\LatePunchWarning::MESSAGE }}">🚩</span> <b>{{ $w->punched_at->format('h:i A') }}</b> · {{ $w->reasonText() }}
                            <div class="muted">{{ $w->place }}@if ($w->mapsUrl()) · <a href="{{ $w->mapsUrl() }}" target="_blank" rel="noopener">mapa</a>@endif · {{ $w->acknowledged_at ? 'Leído '.$w->acknowledged_at->format('h:i A') : 'Sin leer' }}</div>
                        @endif
                    </td>
                </tr>
            @endforeach
        </table>
    </div>
    @if ($isToday)
        <div class="card">
            <button class="btn" type="submit">Guardar asistencia</button>
            <span class="muted small">Lo que deje en «—» no se registra. Quien ya ponchó toma su ponche como entrada.@if (! $me->hasPermission('attendance.approve')) Las entradas sin ponche quedan por aprobar por la gerencia o el/la encargado/a.@endif</span>
        </div>
    @endif
</form>
<script>
document.querySelectorAll('input[data-fill]').forEach(function (r) {
    r.addEventListener('change', function () {
        var t = document.getElementById('hora-' + r.dataset.fill);
        if (t && !t.value) { var d = new Date(); t.value = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0'); }
    });
});
</script>
@endsection
