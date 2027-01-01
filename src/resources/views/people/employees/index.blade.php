@extends('layouts.app')
@section('title', 'Empleados')
@section('content')
@php($tabs = ['active' => 'Activos', 'suspended' => 'Suspendidos', 'inactive' => 'Inactivos', 'terminated' => 'Desvinculados', 'todos' => 'Todos'])
<div class="head">
    <div><h1>Empleados</h1><p class="muted">Ficha operativa. Salario, banco y nómina se manejan en el SICF.</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
    @can('payroll.payslips')<a class="btn ghost" href="{{ route('people.payslips.index') }}">Comprobantes de pago</a>@endcan
    @can('employees.manage')<div style="display:flex;gap:8px">
        <form method="post" action="{{ route('people.employees.sicf-link') }}">@csrf<button class="btn ghost" type="submit">Enlazar con el SICF</button></form><a class="btn ghost" href="{{ route('people.employees.sicf-import') }}">Importar del SICF</a>
        <a class="btn" href="{{ route('people.employees.create') }}">Nuevo empleado</a></div>@endcan
    </div>
</div>
<div class="tabs">
    @foreach ($tabs as $value => $label)
        <a href="{{ route('people.employees.index', ['estado' => $value, 'q' => $q ?: null]) }}" @class(['on' => $status === $value])>
            {{ $label }} <span class="muted small">{{ $value === 'todos' ? $counts->sum() : ($counts[$value] ?? 0) }}</span></a>
    @endforeach
</div>
<form class="card" method="get" style="display:flex;gap:10px;padding:14px">
    <input type="hidden" name="estado" value="{{ $status }}">
    <input type="search" name="q" value="{{ $q }}" placeholder="Buscar por nombre, código, puesto o área{{ $personal ? ', cédula' : '' }}" aria-label="Buscar">
    <button class="btn ghost" type="submit">Buscar</button>
</form>
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <thead><tr><th>Código</th><th>Nombre</th>@if ($personal)<th>Cédula</th>@endif<th>Puesto / área</th><th>Ingreso</th><th>Usuario</th><th>SICF</th><th>Estado</th></tr></thead>
        <tbody>
        @forelse ($employees as $e)
            <tr>
                <td class="mono">{{ $e->code }}</td>
                <td><a href="{{ route('people.employees.show', $e) }}">{{ $e->fullName() }}</a></td>
                @if ($personal)<td class="mono small">{{ $e->formattedDocument() ?? '—' }}</td>@endif
                <td>{{ $e->position_title ?? '—' }}<div class="muted small">{{ $e->department }}</div></td>
                <td class="small">{{ $e->hire_date?->format('d/m/Y') ?? '—' }}</td>
                <td class="small mono">{{ $e->user?->username ?? '—' }}</td>
                <td>@if ($e->sicf_employee_id)<span class="badge ok">Enlazado</span>@else<span class="badge off">Pendiente</span>@endif</td>
                <td><span @class(['badge', 'ok' => $e->status === 'active', 'bad' => $e->status === 'terminated', 'off' => in_array($e->status, ['inactive', 'suspended'])])>{{ $e->statusLabel() }}</span></td>
            </tr>
        @empty
            <tr><td colspan="8" class="muted">Sin empleados en esta vista.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $employees->links() }}
@endsection
