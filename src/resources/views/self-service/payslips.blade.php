@extends('layouts.app')
@section('title', 'Volantes de pago')
@section('content')
<div class="head"><div><h1>Volantes de pago</h1><p class="muted">Se consultan directamente en la nómina (SICF). Solo usted ve los suyos.</p></div></div>
@if ($result['status'] !== 'ok')
    <div class="alert warn">{{ $result['message'] }}</div>
@elseif (! $result['data'])
    <div class="card muted">Todavía no hay volantes publicados en el SICF.@if ($legacy) Sus volantes anteriores están abajo.@endif</div>
@else
    <div class="card" style="padding:0">
        <table>
            <tr><th>Período</th><th>Fecha de pago</th><th style="text-align:right">Bruto</th><th style="text-align:right">Descuentos</th><th style="text-align:right">Neto</th><th></th></tr>
            @foreach ($result['data'] as $p)
                <tr>
                    <td><b>{{ $p['period'] ?: (($p['period_start'] ?? '').' – '.($p['period_end'] ?? '')) }}</b></td>
                    <td>{{ $p['pay_date'] ? \Illuminate\Support\Carbon::parse($p['pay_date'])->format('d/m/Y') : '—' }}</td>
                    <td class="mono" style="text-align:right">{{ $p['gross'] !== null ? number_format((float) $p['gross'], 2) : '—' }}</td>
                    <td class="mono" style="text-align:right">{{ $p['deductions'] !== null ? number_format((float) $p['deductions'], 2) : '—' }}</td>
                    <td class="mono" style="text-align:right"><b>{{ $p['net'] !== null ? $p['currency'].' '.number_format((float) $p['net'], 2) : '—' }}</b></td>
                    <td><a class="btn ghost sm" href="{{ route('account.payslip', array_filter(['payslip' => $p['id'], 'parte' => $p['part'] ?? null])) }}">Ver</a></td>
                </tr>
            @endforeach
        </table>
    </div>
@endif
@if ($legacy)
    <h2 style="margin-top:22px">Volantes del portal anterior</h2>
    <p class="muted small">Histórico de las quincenas aprobadas o pagadas en el portal anterior. Solo consulta.</p>
    <div class="card" style="padding:0">
        <table>
            <tr><th>Período</th><th>Fecha de pago</th><th style="text-align:right">Bruto</th><th style="text-align:right">Descuentos</th><th style="text-align:right">Neto</th><th></th></tr>
            @foreach ($legacy as $p)
                <tr>
                    <td><b>{{ $p['period'] }}</b>@unless (\App\Domain\SelfService\PayslipDocument::isChristmas($p))<div class="muted small">{{ \Illuminate\Support\Carbon::parse($p['period_start'])->format('d/m/Y') }} – {{ \Illuminate\Support\Carbon::parse($p['period_end'])->format('d/m/Y') }}</div>@endunless</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($p['pay_date'])->format('d/m/Y') }}</td>
                    <td class="mono" style="text-align:right">{{ number_format((float) $p['gross'], 2) }}</td>
                    <td class="mono" style="text-align:right">{{ number_format((float) $p['deductions'], 2) }}</td>
                    <td class="mono" style="text-align:right"><b>RD$ {{ number_format((float) $p['net'], 2) }}</b></td>
                    <td><a class="btn ghost sm" href="{{ route('account.payslip.legacy', $p['id']) }}" target="_blank">PDF</a></td>
                </tr>
            @endforeach
        </table>
    </div>
@endif
@endsection
