@extends('layouts.app')
@section('title', 'Órdenes de trabajo')
@section('content')
@php($tabs = ['abiertas' => 'Abiertas', 'ejecucion' => 'En ejecución', 'vencidas' => 'Vencidas', 'sin-salir' => 'Sin salir', 'por-cerrar' => 'Por cerrar', 'pending' => 'Sin asignar', 'postponed' => 'Pospuestas', 'completed' => 'Completadas', 'cancelled' => 'Canceladas', 'todas' => 'Todas'])
<div class="head">
    <div><h1>Órdenes de trabajo</h1>
        <p class="muted">Los tickets nacen en DomISP; aquí se asignan y se ejecutan.
            @if ($lastSync) Última sincronización: {{ $lastSync->started_at->diffForHumans() }}{{ $lastSync->errors ? ' (con errores)' : '' }}.@endif</p></div>
    @can('orders.manage')
        <form method="post" action="{{ route('orders.sync') }}">@csrf<button class="btn ghost" type="submit">Sincronizar con DomISP</button></form>
    @endcan
</div>
<div class="grid g5" style="margin-bottom:14px">
    <a class="card stat" href="{{ route('orders.index', ['estado' => 'abiertas']) }}"><b>{{ $counts['abiertas'] }}</b><span>Abiertas</span></a>
    <a class="card stat" href="{{ route('orders.index', ['estado' => 'vencidas']) }}"><b @style(['color:var(--bad)' => $counts['vencidas'] > 0])>{{ $counts['vencidas'] }}</b><span>Vencidas</span></a>
    <a class="card stat" href="{{ route('orders.index', ['estado' => 'sin-salir']) }}"><b @style(['color:#b7791f' => $counts['sin-salir'] > 0])>{{ $counts['sin-salir'] }}</b><span>Sin salir (+{{ $unstartedHours }} h)</span></a>
    <a class="card stat" href="{{ route('orders.index', ['estado' => 'pending']) }}"><b>{{ $counts['pending'] }}</b><span>Sin asignar</span></a>
    <a class="card stat" href="{{ route('orders.index', ['estado' => 'postponed']) }}"><b>{{ $counts['postponed'] }}</b><span>Pospuestas</span></a>
</div>
<div class="tabs">
    @foreach ($tabs as $value => $label)
        <a href="{{ route('orders.index', array_filter(['estado' => $value, 'tecnico' => $tech, 'tipo' => $type, 'q' => $q ?: null, 'desde' => $from, 'hasta' => $to, 'fecha_por' => $from || $to ? $dateBy : null])) }}" @class(['on' => $tab === $value])>{{ $label }}@isset($counts[$value]) <span class="muted small">{{ $counts[$value] }}</span>@endisset</a>
    @endforeach
</div>
<form class="card" method="get" style="display:flex;gap:10px;padding:14px;flex-wrap:wrap">
    <input type="hidden" name="estado" value="{{ $tab }}">
    <input type="search" name="q" value="{{ $q }}" placeholder="Código, ticket, NIC, cliente o dirección" aria-label="Buscar" style="flex:2;min-width:220px">
    <select name="tecnico" aria-label="Técnico" style="flex:1;min-width:160px">
        <option value="">Todos los técnicos</option>
        @foreach ($technicians as $t)<option value="{{ $t->id }}" @selected($tech === $t->id)>{{ $t->fullName() }}</option>@endforeach
    </select>
    <select name="tipo" aria-label="Tipo" style="flex:1;min-width:160px">
        <option value="">Todos los tipos</option>
        @foreach ($types as $t)<option value="{{ $t->id }}" @selected($type === $t->id)>{{ $t->name }}</option>@endforeach
    </select>
    <select name="fecha_por" aria-label="Fecha de" style="min-width:150px">
        <option value="apertura" @selected($dateBy === 'apertura')>Fecha de apertura</option>
        <option value="completada" @selected($dateBy === 'completada')>Fecha completada</option>
    </select>
    <input type="date" name="desde" value="{{ $from }}" aria-label="Desde" title="Desde">
    <input type="date" name="hasta" value="{{ $to }}" aria-label="Hasta" title="Hasta">
    <button class="btn ghost" type="submit">Filtrar</button>
    @if ($from || $to || $q || $tech || $type)<a class="btn ghost" href="{{ route('orders.index', ['estado' => $tab]) }}">Quitar filtros</a>@endif
</form>
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <thead><tr><th>Orden</th><th>Cliente</th><th>Tipo</th><th>Técnico</th><th>Vence</th><th>Estado</th></tr></thead>
        <tbody>
        @forelse ($orders as $o)
            <tr @style(['background:#fff7f6' => $o->isOverdue()])>
                <td><a class="mono" href="{{ route('orders.show', $o) }}">{{ $o->code }}</a>
                    @if ($o->domisp_order_id)<div class="muted small">DomISP #{{ $o->domisp_order_id }}</div>@endif</td>
                <td>{{ $o->client_name ?? '—' }}<div class="muted small">{{ $o->nic }}{{ $o->zone ? ' · '.$o->zone : '' }}</div></td>
                <td class="small">{{ $o->type->name }}</td>
                <td class="small">{{ $o->technician?->fullName() ?? '—' }}@if ($o->members->isNotEmpty())<div class="muted">+ {{ $o->members->map->fullName()->implode(', ') }}</div>@endif</td>
                <td class="small" style="white-space:nowrap">{{ $o->due_at?->format('d/m H:i') ?? ($o->status === 'assigned' ? 'al salir' : '—') }}</td>
                <td>@include('orders._status', ['order' => $o])</td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">No hay órdenes en esta vista.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $orders->links() }}
@endsection
