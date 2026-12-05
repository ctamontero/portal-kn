{{-- 2.29 · Un comprobante de pago listo para imprimir. $employee, $p (forma del SICF), $source --}}
@php($d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '—')
<div class="slip">
    <div class="slip-head">
        <img src="{{ asset('img/logo-mark.png') }}" alt="" class="slip-logo">
        <div style="flex:1"><b class="slip-co">{{ config('portalkn.company.name', 'Soluciones Liven, S.R.L.') }}</b>
            <div class="muted small">Kamsys Network @if (config('portalkn.company.rnc'))· RNC {{ config('portalkn.company.rnc') }}@endif</div></div>
        <div style="text-align:right"><b style="font-size:17px">Comprobante de pago</b><div class="muted small">{{ $source }}</div></div>
    </div>
    <table class="slip-info">
        <tr><th>Empleado</th><td>{{ $employee->fullName() }}</td><th>Código</th><td class="mono">{{ $employee->code ?: '—' }}</td></tr>
        <tr><th>Cédula</th><td class="mono">{{ $employee->document_number ?: '—' }}</td><th>Puesto</th><td>{{ $employee->position_title ?: '—' }}</td></tr>
        <tr><th>Período</th><td>{{ $p['period'] ?: '' }} {{ ($p['period_start'] ?? null) ? '('.$d($p['period_start']).' al '.$d($p['period_end'] ?? null).')' : '' }}</td>
            <th>Fecha de pago</th><td>{{ $d($p['pay_date'] ?? null) }}</td></tr>
    </table>
    <div class="slip-cols">
        <div><h3>Ingresos</h3><table>
            @forelse ($p['earnings'] as $l)<tr><td>{{ $l['concept'] }}</td><td class="mono r">{{ number_format((float) $l['amount'], 2) }}</td></tr>
            @empty<tr><td class="muted">Sin detalle</td><td></td></tr>@endforelse
            <tr class="tot"><th>Total bruto</th><th class="mono r">{{ number_format((float) $p['gross'], 2) }}</th></tr>
        </table></div>
        <div><h3>Descuentos</h3><table>
            @forelse ($p['deductions_detail'] as $l)<tr><td>{{ $l['concept'] }}</td><td class="mono r">{{ number_format((float) $l['amount'], 2) }}</td></tr>
            @empty<tr><td class="muted">Sin detalle</td><td></td></tr>@endforelse
            <tr class="tot"><th>Total descuentos</th><th class="mono r">{{ number_format((float) $p['deductions'], 2) }}</th></tr>
        </table></div>
    </div>
    <div class="slip-net">Neto a pagar: <b class="mono">{{ $p['currency'] === 'DOP' ? 'RD$' : $p['currency'] }} {{ number_format((float) $p['net'], 2) }}</b></div>
    @if (! empty($p['notes']))<p class="muted small">{{ $p['notes'] }}</p>@endif
    <div class="slip-sign"><div>Recibido conforme</div><div>Firma autorizada</div></div>
    <div class="slip-foot">Portal KN · impreso el {{ now()->format('d/m/Y h:i A') }} por {{ auth()->user()->name }}</div>
</div>
