@extends('layouts.app')
@section('title', 'Mis órdenes')
@section('content')
<div class="head"><div><h1>Mis órdenes</h1><p class="muted">Abiertas y completadas en los últimos 7 días.</p></div></div>
@if (! $linked)
    <div class="alert warn">Su usuario no está enlazado con una ficha de empleado; pídale a la oficina que lo enlace para ver sus órdenes.</div>
@endif
<div class="grid g2">
@forelse ($orders as $o)
    <a class="card order-card" href="{{ route('orders.show', $o) }}" @style(['border-color:var(--bad)' => $o->isOverdue()])>
        <div style="display:flex;justify-content:space-between;gap:8px"><b class="mono">{{ $o->code }}</b>@include('orders._status', ['order' => $o])</div>
        <div style="margin:6px 0 2px;font-weight:600">{{ $o->client_name ?? $o->title }}</div>
        <div class="muted small">{{ $o->type->name }} · NIC {{ $o->nic ?? '—' }}</div>
        @if ($o->locationRevealed())<div class="small">{{ $o->address }}</div>@endif
        @if ($o->isOpen() && isset(\App\Models\WorkOrder::STEPS[$o->fieldStep()]))<div class="small" style="margin-top:6px;color:var(--blue);font-weight:600">Siguiente: {{ \App\Models\WorkOrder::STEPS[$o->fieldStep()] }}</div>@endif
        @if ($o->due_at && $o->isOpen())<div class="small muted">Vence {{ $o->due_at->format('d/m H:i') }}</div>@endif
        @if ($o->status === 'assigned')<div class="small muted">El plazo empieza al marcar «En camino».</div>@endif
    </a>
@empty
    <div class="card muted">No tiene órdenes asignadas.</div>
@endforelse
</div>
@endsection
