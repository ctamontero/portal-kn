@extends('layouts.app')
@section('title', 'Inicio')
@section('content')
<div class="head"><div>
    <h1>Hola, {{ auth()->user()->display_name ?: strtok(auth()->user()->name, ' ') }}</h1>
    <p class="muted">Portal KN {{ config('portalkn.version') }} · {{ now()->translatedFormat('l j \d\e F \d\e Y') }}</p>
</div></div>

@if ($orders && isset($orders['open']))
    <div class="grid g4" style="margin-bottom:18px">
        <a class="card stat" href="{{ route('orders.index') }}"><b>{{ $orders['open'] }}</b><span>Órdenes abiertas</span></a>
        <a class="card stat" href="{{ route('orders.index', ['estado' => 'vencidas']) }}"><b @style(['color:var(--bad)' => $orders['overdue'] > 0])>{{ $orders['overdue'] }}</b><span>Vencidas</span></a>
        <a class="card stat" href="{{ route('orders.index', ['estado' => 'pending']) }}"><b>{{ $orders['unassigned'] }}</b><span>Sin asignar</span></a>
        <div class="card stat"><b>{{ $orders['done_today'] }}</b><span>Completadas hoy</span></div>
    </div>
@elseif ($orders)
    <a class="card stat" href="{{ route('orders.mine') }}" style="display:block;max-width:280px;margin-bottom:18px"><b>{{ $orders['mine'] }}</b><span>Mis órdenes abiertas</span></a>
@endif

@if ($stats)
    <div class="grid g4" style="margin-bottom:18px">
        <div class="card stat"><b>{{ $stats['users_active'] }}</b><span>Usuarios activos</span></div>
        <div class="card stat"><b>{{ $stats['users_inactive'] }}</b><span>Usuarios inactivos</span></div>
        <div class="card stat"><b>{{ $stats['failed_24h'] }}</b><span>Accesos fallidos (24 h)</span></div>
        <div class="card stat"><b>{{ $stats['changes_7d'] }}</b><span>Cambios auditados (7 días)</span></div>
    </div>
@endif

@if ($people)
    <div class="grid g4" style="margin-bottom:18px">
        <a class="card stat" href="{{ route('people.employees.index') }}"><b>{{ $people['active'] }}</b><span>Empleados activos</span></a>
        <div class="card stat"><b>{{ $people['without_user'] }}</b><span>Activos sin usuario del portal</span></div>
        <div class="card stat"><b>{{ $people['sicf_pending'] }}</b><span>Activos sin enlace con el SICF</span></div>
    </div>
@endif

<div class="card">
    <h2>Estado del portal</h2>
    <p class="muted" style="margin:0">Disponible: acceso y auditoría, empleados con enlace al SICF, órdenes de trabajo con DomISP, app de técnicos,
        Mi cuenta, asistencia y desempeño, flotilla, Mapa FTTH, biblioteca, WhatsApp, migración del portal anterior y sitio público (Fases 1 a 10).
        Lo pendiente está en PENDIENTES.md del paquete.</p>
</div>
@endsection
