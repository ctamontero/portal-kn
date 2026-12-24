{{-- 2.29 · Un comprobante de pago listo para imprimir (2.39: electrónico, con QR y sin firmas). $employee, $p (forma del SICF), $source --}}
@php($d = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->format('d/m/Y') : '—')
<div class="slip">
    <div class="slip-head">
        <img src="{{ asset('img/logo-mark.png') }}" alt="" class="slip-logo">
        <div style="flex:1"><b class="slip-co">{{ config('portalkn.company.name', 'Soluciones Liven, S.R.L.') }}</b>
            <div class="muted small">Kamsys Network @if (config('portalkn.company.rnc'))· RNC {{ config('portalkn.company.rnc') }}@endif</div></div>
        <div style="text-align:right"><b style="font-size:17px">{{ \App\Domain\SelfService\PayslipDocument::title($p) }}</b><div class="muted small">{{ $source }}</div></div>
    </div>
    <table class="slip-info">
        <tr><th>Empleado</th><td>{{ $employee->fullName() }}</td><th>Código</th><td class="mono">{{ $employee->code ?: '—' }}</td></tr>
        <tr><th>Cédula</th><td class="mono">{{ $employee->document_number ?: '—' }}</td><th>Puesto</th><td>{{ $employee->position_title ?: '—' }}</td></tr>
        <tr><th>Concepto</th><td>{{ \App\Domain\SelfService\PayslipDocument::concept($p) }}</td>
            <th>Fecha de pago</th><td>{{ $d($p['pay_date'] ?? null) }}</td></tr>
    </table>
    {{-- 2.42 · pago de vacaciones: días, año trabajado, salario diario y monto; abajo, la quincena en que se pagó --}}
    @if (\App\Domain\SelfService\PayslipDocument::isVacation($p))
        <h3 style="margin:12px 0 4px">Vacaciones</h3>
        <table class="slip-info">
            @foreach (\App\Domain\SelfService\PayslipDocument::vacationRows($p) as [$k, $v])
                <tr><th>{{ $k }}</th><td @if ($k === 'Monto de vacaciones') style="font-weight:600" @endif>{{ $v }}</td></tr>
            @endforeach
        </table>
        <p class="muted small" style="margin:8px 0 0">Detalle de la quincena en que se pagó:</p>
    @endif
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
    <div class="slip-net">{{ \App\Domain\SelfService\PayslipDocument::isVacation($p) ? 'Neto depositado' : 'Neto a pagar' }}: <b class="mono">{{ $p['currency'] === 'DOP' ? 'RD$' : $p['currency'] }} {{ number_format((float) $p['net'], 2) }}</b></div>
    @if (! empty($p['notes']))<p class="muted small">{{ $p['notes'] }}</p>@endif
    {{-- 2.39 · comprobante electrónico: QR con los datos del empleado, el monto pagado y el concepto, en lugar de firmas --}}
    <div class="slip-qr">{!! \App\Domain\SelfService\PayslipDocument::qrSvg($employee, $p) !!}
        <div><b>Comprobante electrónico</b></div></div>
    <div class="slip-foot">Fecha de impresión: {{ now()->format('d/m/Y h:i A') }}</div>
</div>
