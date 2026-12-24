@extends('layouts.app')
@section('title', 'Volante de pago')
@section('content')
@php($p = $result['data'])
<div class="head"><div><h1>{{ ($p['kind'] ?? null) === 'VACACIONES' ? 'Volante de pago de vacaciones' : 'Volante de pago' }}</h1><p class="muted"><a href="{{ route('account.payslips') }}">← Volantes</a></p></div>
@if ($result['status'] === 'ok')<button class="btn ghost" type="button" onclick="window.print()">Imprimir</button>@endif</div>
@if ($result['status'] !== 'ok')
    <div class="alert warn">{{ $result['message'] }}</div>
@else
    <div class="card" style="max-width:760px">
        <h2 style="margin-bottom:4px">Soluciones Liven, S.R.L. · Kamsys Network</h2>
        <p class="muted" style="margin-top:0">{{ $employee->fullName() }} · {{ $employee->code }} · {{ $employee->position_title }}</p>
        <table>
            <tr><th style="width:40%">Concepto</th><td>{{ \App\Domain\SelfService\PayslipDocument::concept($p) }}</td></tr>
            <tr><th>Fecha de pago</th><td>{{ $p['pay_date'] ? \Illuminate\Support\Carbon::parse($p['pay_date'])->format('d/m/Y') : '—' }}</td></tr>
        </table>
        {{-- 2.42 · pago de vacaciones --}}
        @if (\App\Domain\SelfService\PayslipDocument::isVacation($p))
            <h2 style="margin:16px 0 4px">Vacaciones</h2>
            <table>
                @foreach (\App\Domain\SelfService\PayslipDocument::vacationRows($p) as [$k, $v])
                    <tr><th style="width:40%">{{ $k }}</th><td @if ($k === 'Monto de vacaciones') style="font-weight:600" @endif>{{ $v }}</td></tr>
                @endforeach
            </table>
            <p class="muted small" style="margin:10px 0 0">Detalle de la quincena en que se pagó:</p>
        @endif
        <div class="grid g2" style="margin-top:16px">
            <div><h2>Ingresos</h2><table>
                @forelse ($p['earnings'] as $l)<tr><td>{{ $l['concept'] }}</td><td class="mono" style="text-align:right">{{ number_format((float) $l['amount'], 2) }}</td></tr>
                @empty<tr><td class="muted">Sin detalle</td></tr>@endforelse
                <tr><th>Total bruto</th><th class="mono" style="text-align:right">{{ number_format((float) $p['gross'], 2) }}</th></tr>
            </table></div>
            <div><h2>Descuentos</h2><table>
                @forelse ($p['deductions_detail'] as $l)<tr><td>{{ $l['concept'] }}</td><td class="mono" style="text-align:right">{{ number_format((float) $l['amount'], 2) }}</td></tr>
                @empty<tr><td class="muted">Sin detalle</td></tr>@endforelse
                <tr><th>Total descuentos</th><th class="mono" style="text-align:right">{{ number_format((float) $p['deductions'], 2) }}</th></tr>
            </table></div>
        </div>
        <p style="font-size:20px;margin:18px 0 0">{{ \App\Domain\SelfService\PayslipDocument::isVacation($p) ? 'Neto depositado' : 'Neto a pagar' }}: <b class="mono">{{ $p['currency'] }} {{ number_format((float) $p['net'], 2) }}</b></p>
        @if ($p['notes'])<p class="muted small">{{ $p['notes'] }}</p>@endif
        {{-- 2.39 · comprobante electrónico con QR --}}
        <div style="display:flex;gap:14px;align-items:center;margin-top:16px">{!! \App\Domain\SelfService\PayslipDocument::qrSvg($employee, $p, 120) !!}
            <div class="muted small"><b>Comprobante electrónico</b></div></div>
    </div>
@endif
@endsection
