@extends('layouts.app')
@section('title', 'Comprobantes de pago · '.$employee->fullName())
@section('content')
@php($d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '—')
<div class="head"><div><h1>Comprobantes de pago</h1>
    <p class="muted">{{ $employee->fullName() }} · <span class="mono">{{ $employee->code }}</span> · {{ $employee->position_title ?? 'Sin puesto' }}</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn ghost" href="{{ route('people.payslips.index') }}">Todos los empleados</a>
        @can('employees.view')<a class="btn ghost" href="{{ route('people.employees.show', $employee) }}">Ficha</a>@endcan
    </div>
</div>
<h2>Nómina (SICF)</h2>
@if ($result['status'] !== 'ok')
    <div class="alert warn">{{ $result['message'] }}</div>
@elseif (! $result['data'])
    <div class="card muted">No hay comprobantes publicados en el SICF para este empleado.</div>
@else
    <div class="card" style="padding:0"><table>
        <tr><th>Período</th><th>Fecha de pago</th><th style="text-align:right">Bruto</th><th style="text-align:right">Descuentos</th><th style="text-align:right">Neto</th><th></th></tr>
        @foreach ($result['data'] as $p)
            <tr>
                <td><b>{{ \App\Http\Controllers\People\EmployeePayslipController::periodLabel($p) ?: '—' }}</b></td>
                <td>{{ $d($p['pay_date']) }}</td>
                <td class="mono" style="text-align:right">{{ $p['gross'] !== null ? number_format((float) $p['gross'], 2) : '—' }}</td>
                <td class="mono" style="text-align:right">{{ $p['deductions'] !== null ? number_format((float) $p['deductions'], 2) : '—' }}</td>
                <td class="mono" style="text-align:right"><b>{{ $p['net'] !== null ? number_format((float) $p['net'], 2) : '—' }}</b></td>
                <td><a class="btn ghost sm" href="{{ route('people.payslips.show', [$employee, $p['id']]) }}">Ver e imprimir</a></td>
            </tr>
        @endforeach
    </table></div>
@endif
@if ($legacy)
    <h2 style="margin-top:22px">Portal anterior</h2>
    <div class="card" style="padding:0"><table>
        <tr><th>Período</th><th>Fecha de pago</th><th style="text-align:right">Bruto</th><th style="text-align:right">Descuentos</th><th style="text-align:right">Neto</th><th></th></tr>
        @foreach ($legacy as $p)
            <tr>
                <td><b>{{ \App\Http\Controllers\People\EmployeePayslipController::periodLabel($p) }}</b></td>
                <td>{{ $d($p['pay_date']) }}</td>
                <td class="mono" style="text-align:right">{{ number_format((float) $p['gross'], 2) }}</td>
                <td class="mono" style="text-align:right">{{ number_format((float) $p['deductions'], 2) }}</td>
                <td class="mono" style="text-align:right"><b>{{ number_format((float) $p['net'], 2) }}</b></td>
                <td><a class="btn ghost sm" href="{{ route('people.payslips.legacy', [$employee, $p['id']]) }}" target="_blank">PDF</a></td>
            </tr>
        @endforeach
    </table></div>
@endif
@endsection
