@extends('layouts.app')
@section('title', 'Comprobantes de pago · '.$employee->fullName())
@section('content')
@php($d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '—')
<div class="head"><div><h1>Comprobantes de pago</h1>
    <p class="muted">{{ $employee->fullName() }} · <span class="mono">{{ $employee->code }}</span> · {{ $employee->position_title ?? 'Sin puesto' }}
        · ✉ {{ $email ? \App\Domain\SelfService\PayslipMailer::shownEmail($email) : 'sin correo en la ficha' }}</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        <a class="btn ghost" href="{{ route('people.payslips.index') }}">Todos los empleados</a>
        @can('employees.view')<a class="btn ghost" href="{{ route('people.employees.show', $employee) }}">Ficha</a>@endcan
    </div>
</div>
@unless ($mailReady)<div class="alert warn">Para enviar comprobantes por correo, configure el servidor en <a href="{{ route('integrations.mail') }}">Configuraciones → Correo electrónico</a>.</div>@endunless
@if ($mailReady && ! $email)<div class="alert warn">{{ $employee->fullName() }} no tiene correo: agréguelo en su ficha para enviarle los comprobantes.</div>@endif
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
                @php($ps = array_filter(['employee' => $employee, 'payslip' => $p['id'], 'parte' => $p['part'] ?? null]))
                <td style="white-space:nowrap"><a class="btn ghost sm" href="{{ route('people.payslips.show', $ps) }}">Ver e imprimir</a>
                    <a class="btn ghost sm" href="{{ route('people.payslips.pdf', $ps) }}" target="_blank">PDF</a>
                    @include('people.payslips._send', ['source' => ($p['part'] ?? null) ? 'vacaciones' : 'sicf', 'ref' => $p['id'], 'small' => true])</td>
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
                <td style="white-space:nowrap"><a class="btn ghost sm" href="{{ route('people.payslips.legacy', [$employee, $p['id']]) }}" target="_blank">PDF</a>
                    @include('people.payslips._send', ['source' => 'anterior', 'ref' => $p['id'], 'small' => true])</td>
            </tr>
        @endforeach
    </table></div>
@endif
@if ($sent->isNotEmpty())
    <h2 style="margin-top:22px">Enviados por correo</h2>
    <div class="card" style="padding:0"><table>
        <tr><th>Concepto</th><th>Correo</th><th>Estado</th><th>Fecha</th></tr>
        @foreach ($sent as $m)
            <tr><td>{{ $m->concept ?: $m->period }}</td><td>{{ $m->email ? \App\Domain\SelfService\PayslipMailer::shownEmail($m->email) : '—' }}</td>
                <td><span class="badge {{ $m->status === 'sent' ? 'ok' : ($m->status === 'failed' ? 'bad' : 'off') }}">{{ $m->statusLabel() }}</span>
                    @if ($m->error)<div class="muted small">{{ $m->error }}</div>@endif</td>
                <td>{{ ($m->sent_at ?? $m->created_at)->format('d/m/Y h:i A') }}</td></tr>
        @endforeach
    </table></div>
@endif
@endsection
