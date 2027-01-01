@extends('layouts.app')
@section('title', 'Códigos de los teléfonos')
@section('content')
{{-- 2.55 · códigos de desbloqueo de cada flota (Kamsys MDM), solo superusuarios --}}
<div class="head"><div><h1>Teléfonos de la flota · códigos</h1>
    <p class="muted">En el teléfono: 7 toques al logo → <b>Emergencia</b> → ID del teléfono y código. Los códigos cambian cada hora;
        los de esta hora valen hasta las <b>{{ $until->format('g:i a') }}</b>.</p></div>
    <form method="get" style="display:flex;gap:6px"><input name="q" value="{{ $q }}" placeholder="Flota o ID" style="max-width:180px"><button class="btn ghost">Buscar</button></form>
</div>
@if ($phones->isEmpty())
    <div class="card"><p class="muted" style="margin:0">Aún no hay teléfonos. Aparecen solos cuando alguien entra a Kamsys Agents 1.30 o superior en un teléfono con Kamsys MDM 1.26 o superior.</p></div>
@endif
<div class="fp-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:12px">
    @foreach ($phones as $ph)
        @php($emp = $ph->currentEmployee())
        <div class="card" style="margin:0">
            <div style="display:flex;justify-content:space-between;align-items:baseline">
                <h2 style="margin:0">{{ $ph->fleet_label ?: 'Sin etiqueta' }}</h2>
                <span class="small muted">ID <b style="letter-spacing:2px">{{ $ph->short_id }}</b></span>
            </div>
            <p class="small muted" style="margin:4px 0 10px">{{ $emp ? 'La usa '.$emp->fullName() : 'Sin usuario ahora' }}
                @if ($ph->model)· {{ $ph->model }}@endif @if ($ph->last_seen_at)· visto {{ $ph->last_seen_at->diffForHumans() }}@endif</p>
            @foreach ($ph->codes() as $action => $c)
                <div style="margin-bottom:8px">
                    <div class="small">{{ $c['label'] }}</div>
                    <div style="font-size:28px;font-weight:700;letter-spacing:4px;font-family:ui-monospace,monospace;color:{{ $action === 'liberar' ? '#b42318' : '#071a42' }}">{{ $c['code'] }}</div>
                </div>
            @endforeach
            <form method="post" action="{{ route('fleet.phones.destroy', $ph) }}" onsubmit="return confirm('¿Quitar este teléfono de la lista?')">@csrf @method('DELETE')
                <button class="btn ghost sm" type="submit">Quitar de la lista</button></form>
        </div>
    @endforeach
</div>
<p class="small muted" style="margin-top:12px">⚠ El código de <b>liberar</b> quita la gestión de la empresa: el teléfono queda libre y se puede desinstalar la app. Cada consulta de esta página queda en la auditoría.</p>
<script>setTimeout(function () { location.reload(); }, 5 * 60 * 1000);</script>
@endsection
