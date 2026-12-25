@extends('layouts.app')
@section('title', 'Mi ficha')
@section('content')
<div class="head"><div><h1>Mi ficha</h1><p class="muted">Si algún dato está mal, pídale a la administración que lo corrija.</p></div></div>
@if (! $employee)
    <div class="card"><p class="muted" style="margin:0">Su usuario aún no está enlazado con una ficha de empleado.</p></div>
@else
    <div class="card" style="max-width:720px">
        <table>
            <tr><th style="width:38%">Nombre</th><td>{{ $employee->fullName() }}</td></tr>
            <tr><th>Código</th><td class="mono">{{ $employee->code }}</td></tr>
            <tr><th>Puesto</th><td>{{ $employee->position_title ?? '—' }}@if ($employee->jobPosition) · <a href="{{ route('my-position') }}">ver mi perfil de puesto</a>@endif</td></tr>
            <tr><th>Área</th><td>{{ $employee->department ?? '—' }}</td></tr>
            <tr><th>Fecha de ingreso</th><td>{{ $employee->hire_date?->format('d/m/Y') ?? '—' }}</td></tr>
            <tr><th>Estado</th><td>{{ $employee->statusLabel() }}</td></tr>
            <tr><th>{{ \App\Models\Employee::DOCUMENT_TYPES[$employee->document_type] ?? 'Documento' }}</th><td class="mono">{{ $employee->formattedDocument() ?? '—' }}</td></tr>
            <tr><th>Teléfono</th><td>{{ $employee->phone ?? '—' }}</td></tr>
            <tr><th>Correo</th><td>{{ $employee->email ?? '—' }}</td></tr>
            <tr><th>Dirección</th><td>{{ $employee->address ?? '—' }}</td></tr>
        </table>
    </div>
    <div class="card" style="max-width:720px">
        <h2>Métricas y Bonificaciones</h2>
        @php($kpis = app(\App\Domain\Attendance\PerformanceService::class)->selfItems($employee, now()))
        <p class="muted small" style="margin-top:0">{{ ucfirst(now()->translatedFormat('F Y')) }} · solo porcentajes de cumplimiento</p>
        <div class="grid" style="grid-template-columns:repeat({{ count($kpis) }},1fr);gap:10px;margin-bottom:12px">
            @foreach ($kpis as $k)
                <div class="stat"><b>{{ $k['value'] === null ? '—' : rtrim(rtrim(number_format($k['value'], 1), '0'), '.').' %' }}</b><span>{{ $k['label'] }}@if ($k['detail'])<br><small class="muted">{{ $k['detail'] }}</small>@endif</span></div>
            @endforeach
        </div>
        <p class="muted" style="margin:0">{{ config('portalkn.metrics.message') }}</p>
    </div>
@endif
@endsection
