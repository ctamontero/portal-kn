@extends('layouts.app')
@section('title', 'Asistencia del mes')
@section('content')
<div class="head"><div><h1>Asistencia · {{ ucfirst($month->translatedFormat('F Y')) }}</h1><p class="muted">Solo registro y reportes: nada se descuenta automáticamente.</p></div>
<div style="display:flex;gap:8px">@include('attendance._month_nav')<a class="btn ghost" href="{{ route('attendance.month', ['mes' => $month->format('Y-m'), 'formato' => 'csv']) }}">Descargar CSV</a></div></div>
@include('attendance._tabs')
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <tr><th>Empleado</th><th>Laborables</th><th>Presente</th><th>Tarde</th><th>Ausente</th><th>Sin salida</th><th>Permiso</th><th>Min. tarde</th><th>Extra</th><th>% asist.</th><th>% puntual.</th></tr>
        @foreach ($rows as $r)
            @php($s = $r['s'])
            <tr>
                <td><a href="{{ route('attendance.employee', [$r['employee'], 'mes' => $month->format('Y-m')]) }}">{{ $r['employee']->fullName() }}</a></td>
                <td>{{ $s['scheduled'] }}</td><td>{{ $s['present'] }}</td><td>{{ $s['late'] }}</td>
                <td @style(['color:var(--bad);font-weight:600' => $s['absent'] > 0])>{{ $s['absent'] }}</td><td>{{ $s['incomplete'] }}</td><td>{{ $s['leave'] }}</td>
                <td>{{ $s['late_minutes'] }}</td><td>{{ \App\Domain\Attendance\AttendanceService::minutes($s['overtime_minutes']) }}</td>
                <td><b>{{ $s['attendance_pct'] ?? '—' }}</b></td><td><b>{{ $s['punctuality_pct'] ?? '—' }}</b></td>
            </tr>
        @endforeach
    </table>
</div>
@endsection
