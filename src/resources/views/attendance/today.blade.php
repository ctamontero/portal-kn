@extends('layouts.app')
@section('title', 'Asistencia de hoy')
@section('content')
<div class="head"><div><h1>Asistencia</h1><p class="muted">{{ ucfirst(now()->translatedFormat('l j \d\e F \d\e Y')) }}</p></div></div>
@include('attendance._tabs')
@php($c = $rows->countBy(fn ($r) => $r['day']['status'] ?? 'libre'))
<div class="grid g4" style="margin-bottom:14px">
    <div class="card stat"><b style="color:var(--ok)">{{ ($c['presente'] ?? 0) }}</b><span>Presentes a tiempo</span></div>
    <div class="card stat"><b>{{ ($c['tarde'] ?? 0) }}</b><span>Llegaron tarde</span></div>
    <div class="card stat"><b @style(['color:var(--bad)' => ($c['ausente'] ?? 0) > 0])>{{ ($c['ausente'] ?? 0) }}</b><span>Ausentes</span></div>
    <div class="card stat"><b>{{ ($c['pendiente'] ?? 0) }}</b><span>Sin marcar aún</span></div>
</div>
<div class="card" style="padding:0">
    <table>
        <tr><th>Empleado</th><th>Horario</th><th>Entrada</th><th>Salida</th><th>Estado</th></tr>
        @foreach ($rows as $r)
            @php($d = $r['day'])
            <tr>
                <td><a href="{{ route('attendance.employee', $r['employee']) }}">{{ $r['employee']->fullName() }}</a> <span class="muted small">{{ $r['employee']->position_title }}</span></td>
                <td class="muted small">{{ $d['shift'] ?? 'Libre' }}</td>
                <td>{{ $d && $d['in'] ? $d['in']->format('h:i A') : '—' }}@if ($d && $d['late_minutes']) <span class="muted small">(+{{ $d['late_minutes'] }} min)</span>@endif</td>
                <td>{{ $d && $d['out'] ? $d['out']->format('h:i A') : '—' }}</td>
                <td>@if ($d)<span class="badge {{ \App\Domain\Attendance\AttendanceService::statusBadge($d['status']) }}">{{ \App\Domain\Attendance\AttendanceService::statusLabel($d['status']) }}</span>@if ($d['note']) <span class="muted small">{{ $d['note'] }}</span>@endif @else <span class="muted">—</span>@endif</td>
            </tr>
        @endforeach
    </table>
</div>
@endsection
