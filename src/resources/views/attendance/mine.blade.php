@extends('layouts.app')
@section('title', 'Mi asistencia')
@section('content')
<div class="head"><div><h1>Mi asistencia</h1><p class="muted">Se marca solo en la oficina. La hora es la del servidor.</p></div>@include('attendance._month_nav')</div>
@if (! $employee)
    <div class="alert warn">Su usuario no está enlazado con una ficha de empleado.</div>
@else
    <div class="grid g2">
        <div class="card">
            <h2>Hoy · {{ ucfirst(now()->translatedFormat('l j \d\e F')) }}</h2>
            @forelse ($today as $m)
                <div>{{ $m->typeLabel() }}: <b>{{ $m->marked_at->format('h:i A') }}</b> <span class="muted small">({{ $m->sourceLabel() }})</span></div>
            @empty
                <p class="muted">Aún no ha marcado hoy.</p>
            @endforelse
            <form method="post" action="{{ route('account.attendance.mark') }}" data-gps style="margin-top:14px">
                @csrf
                <button class="btn" type="submit" style="font-size:18px;padding:14px 26px">{{ $next === 'out' ? 'Marcar salida' : 'Marcar entrada' }}</button>
                <p class="muted small" style="margin-bottom:0">@if ($officeIp) Está en la red de la oficina. @else Fuera de la red de la oficina se usa la ubicación del navegador (debe estar en la oficina). @endif</p>
            </form>
        </div>
        <div>@include('attendance._summary', ['s' => $summary])</div>
    </div>
    <div class="card" style="padding:0">@include('attendance._days', ['days' => $summary['days']])</div>
@endif
<script>
document.querySelectorAll('form[data-gps]').forEach(function (form) {
  form.addEventListener('submit', function (ev) {
    if (form.dataset.sent) { ev.preventDefault(); return; }
    var b = form.querySelector('button'); var go = function () { form.dataset.sent = '1'; b.disabled = true; HTMLFormElement.prototype.submit.call(form); };
    if (!navigator.geolocation) return;
    ev.preventDefault(); b.disabled = true; b.textContent = 'Obteniendo ubicación…';
    var add = function (n, v) { var i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; form.appendChild(i); };
    navigator.geolocation.getCurrentPosition(function (p) { add('gps_lat', p.coords.latitude); add('gps_lng', p.coords.longitude); add('gps_acc', Math.round(p.coords.accuracy || 0)); go(); },
      go, { enableHighAccuracy: true, timeout: 8000, maximumAge: 30000 });
  });
});
</script>
@endsection
