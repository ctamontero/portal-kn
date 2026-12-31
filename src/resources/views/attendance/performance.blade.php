@extends('layouts.app')
@section('title', 'Desempeño')
@section('content')
<div class="head"><div><h1>Desempeño · {{ ucfirst($month->translatedFormat('F Y')) }}</h1><p class="muted">KPI sin montos. Base de Métricas y Bonificaciones (el pago es desarrollo futuro).</p></div>@include('attendance._month_nav')</div>
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <tr><th>Empleado</th><th>Órdenes completadas</th><th>% a tiempo (SLA)</th><th>Respuesta prom.</th><th>Resolución prom.</th><th>Vencidas abiertas</th><th>Satisfacción (1–5)</th><th>% asistencia</th><th>% puntualidad</th></tr>
        @foreach ($rows as $r)
            @php($k = $r['k'])
            <tr>
                <td><a href="{{ route('attendance.employee', [$r['employee'], 'mes' => $month->format('Y-m')]) }}">{{ $r['employee']->fullName() }}</a> <span class="muted small">{{ $r['employee']->position_title }}</span></td>
                @if ($r['field'])
                    <td>{{ $k['orders_completed'] }}</td>
                    <td><b>{{ $k['sla_pct'] === null ? '—' : $k['sla_pct'].' %' }}</b></td>
                    <td>{{ $k['response_hours'] === null ? '—' : $k['response_hours'].' h' }}</td>
                    <td>{{ $k['resolution_hours'] === null ? '—' : $k['resolution_hours'].' h' }}</td>
                    <td @style(['color:var(--bad);font-weight:600' => $k['overdue_open'] > 0])>{{ $k['overdue_open'] }}</td>
                    <td>@if ($k['surveys'])<a href="{{ route('performance.surveys', [$r['employee'], 'mes' => $month->format('Y-m')]) }}" title="Ver las encuestas"><b>{{ \App\Models\OrderSurvey::fmt($k['satisfaction']) }}</b> · {{ $k['satisfaction_pct'] }} %<span class="small"> · {{ $k['surveys'] }} {{ $k['surveys'] === 1 ? 'encuesta' : 'encuestas' }}</span></a>@else<b>—</b>@endif</td>
                @else
                    <td colspan="6" class="muted small">No trabaja órdenes de campo</td>
                @endif
                <td><b>{{ $k['attendance_pct'] === null ? '—' : $k['attendance_pct'].' %' }}</b></td>
                <td><b>{{ $k['punctuality_pct'] === null ? '—' : $k['punctuality_pct'].' %' }}</b></td>
            </tr>
        @endforeach
    </table>
</div>
<p class="muted small">SLA: completadas antes de su vencimiento. Respuesta: de asignada a «En trabajo». Resolución: de «En trabajo» a completada. Satisfacción: promedio de las encuestas al cliente (1 pésimo, 5 excelente; 5 = 100 %) y cuántas encuestas; toque el valor para ver cada encuesta. Las órdenes de brigada cuentan para el jefe y sus compañeros.</p>
@endsection
