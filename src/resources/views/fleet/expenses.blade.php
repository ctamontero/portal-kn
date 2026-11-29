@extends('layouts.app')
@section('title', 'Gastos de flotilla')
@section('content')
@php($approveAll = auth()->user()->hasPermission('fleet.approve'))
@php($approveFuel = \App\Domain\Fleet\FleetService::canApproveFuel(auth()->user()))
@php($super = auth()->user()->isSuperuser())
<div class="head"><div><h1>Gastos de flotilla</h1><p class="muted">Combustible y mantenimiento. Lo aprobado pasa al SICF para contabilizarlo.</p></div>
<a class="btn ghost" href="{{ route('fleet.index') }}">Flotilla</a></div>
<div class="tabs">
    @foreach (['pending' => 'Por aprobar', 'approved' => 'Aprobados', 'rejected' => 'Rechazados'] + ($super ? ['deleted' => 'Eliminados'] : []) as $k => $v)
        <a href="{{ route('fleet.expenses', ['estado' => $k]) }}" @class(['on' => $status === $k])>{{ $v }}</a>
    @endforeach
</div>
@if ($status === 'deleted')<p class="muted">Gastos eliminados por error. No cuentan en ningún total ni los ve el SICF; quedan aquí y en la auditoría.</p>@endif
<p><b>Total: RD$ {{ number_format($total, 2) }}</b></p>
@foreach ([['Combustible', 'combustible', $fuel], ['Mantenimiento y reparaciones', 'mantenimiento', $maintenance]] as [$title, $kind, $rows])
    @php($approve = $kind === 'combustible' ? $approveFuel : $approveAll)
    <div class="card" style="padding:0">
        <h2 style="padding:14px 16px 0">{{ $title }}</h2>
        <table>
            <tr><th>Fecha</th><th>Vehículo</th><th>Detalle</th><th>Monto</th><th>Registró</th><th>@if ($status === 'approved') SICF @elseif ($status === 'deleted') Eliminado @endif</th></tr>
            @forelse ($rows as $r)
                <tr>
                    <td class="small">{{ $kind === 'combustible' ? $r->loaded_at->format('d/m/Y H:i') : $r->performed_at->format('d/m/Y') }}</td>
                    <td><a href="{{ route('fleet.show', $r->vehicle) }}">{{ $r->vehicle->plate }}</a></td>
                    <td class="small">@if ($kind === 'combustible'){{ (float) $r->gallons }} gal · {{ number_format($r->odometer_km) }} km{{ $r->station ? ' · '.$r->station : '' }} · {{ $r->paymentLabel() }}
                        @if ($r->receipt_path) · <a href="{{ route('fleet.file', ['combustible', $r->id]) }}" target="_blank">recibo</a>@endif
                        @if ($r->ncf || $r->supplier_rnc)<div>{{ $r->ncf ? 'NCF '.$r->ncf : '' }}{{ $r->supplier_rnc ? ' · RNC '.$r->supplier_rnc : '' }}{{ $r->itbis !== null ? ' · ITBIS '.number_format($r->itbis, 2) : '' }}{{ $r->ai_confidence ? ' · leído con IA ('.$r->ai_confidence.')' : '' }}</div>@endif
                        @if ($r->missingFiscalData())<div><span class="badge warn">Sin {{ ! $r->ncf && ! $r->supplier_rnc ? 'NCF ni RNC' : (! $r->ncf ? 'NCF' : 'RNC') }}: no da crédito fiscal</span></div>@endif
                        @if ($status === 'pending' && $approve)
                            <details style="margin-top:6px"><summary>Datos del comprobante</summary>
                                <form method="post" action="{{ route('fleet.expenses.receipt', $r) }}" class="grid" style="grid-template-columns:1fr 1fr;gap:6px;margin-top:6px">
                                    @csrf @method('put')
                                    <input name="ncf" value="{{ $r->ncf }}" maxlength="15" placeholder="NCF / e-NCF" style="text-transform:uppercase">
                                    <input name="supplier_rnc" value="{{ $r->supplier_rnc }}" maxlength="13" placeholder="RNC de la estación">
                                    <input type="date" name="receipt_date" value="{{ $r->receipt_date?->toDateString() }}" max="{{ now()->toDateString() }}">
                                    <input name="itbis" value="{{ $r->itbis }}" placeholder="ITBIS">
                                    <input name="price_per_gallon" value="{{ $r->price_per_gallon }}" placeholder="Precio por galón">
                                    <input name="fuel_type" value="{{ $r->fuel_type }}" maxlength="60" placeholder="Combustible">
                                    <input name="security_code" value="{{ $r->security_code }}" maxlength="10" placeholder="Código de seguridad">
                                    <input name="receipt_payment_method" value="{{ $r->receipt_payment_method }}" maxlength="40" placeholder="Forma de pago">
                                    <button class="btn ghost sm" type="submit">Guardar datos</button>
                                </form>
                            </details>
                        @endif
                        @else{{ $r->kindLabel() }}: {{ $r->description }} · {{ $r->paymentLabel() }}@if ($r->invoice_path) · <a href="{{ route('fleet.file', ['mantenimiento', $r->id]) }}" target="_blank">factura</a>@endif @endif
                        @if ($r->review_note)<div class="muted">{{ $r->review_note }}</div>@endif</td>
                    <td class="mono">{{ number_format($r->amount, 2) }}</td>
                    <td class="small">{{ $r->user?->label() }}</td>
                    <td>
                        @if ($status === 'pending' && $approve)
                            <form method="post" action="{{ route('fleet.expenses.review', [$kind, $r->id]) }}" style="display:flex;gap:6px;flex-wrap:wrap">
                                @csrf @method('put')
                                <input type="text" name="note" placeholder="Nota (obligatoria si rechaza)" maxlength="500" style="min-width:160px">
                                <button class="btn sm" name="decision" value="approve" type="submit">Aprobar</button>
                                <button class="btn danger sm" name="decision" value="reject" type="submit">Rechazar</button>
                            </form>
                        @elseif ($status === 'approved')
                            <span class="small">{{ $r->sicf_reference ?? 'pendiente' }}</span>
                        @elseif ($status === 'deleted')
                            <div class="small">{{ $r->deleted_at?->format('d/m/Y H:i') }} · {{ $r->deleter?->label() }}</div>
                            <div class="small muted">{{ $r->delete_reason }}</div>
                        @endif
                        @if ($super && $status !== 'deleted')
                            <details style="margin-top:6px"><summary class="small">Eliminar</summary>
                                <form method="post" action="{{ route('fleet.expenses.destroy', [$kind, $r->id]) }}" style="display:grid;gap:6px;margin-top:6px"
                                      onsubmit="return confirm('¿Eliminar este gasto? Quedará en «Eliminados» y en la auditoría.')">
                                    @csrf @method('delete')
                                    <input type="text" name="reason" required minlength="10" maxlength="500" placeholder="Motivo (ej. recibo duplicado, monto equivocado)">
                                    @if (\App\Domain\Fleet\FleetService::inSicf($r))
                                        <label class="small"><input type="checkbox" name="confirm_sicf" value="1" required> Ya lo anulé en el SICF ({{ $r->sicf_reference }})</label>
                                    @endif
                                    <button class="btn danger sm" type="submit">Eliminar gasto</button>
                                </form>
                            </details>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="muted">Nada en esta lista.</td></tr>
            @endforelse
        </table>
    </div>
@endforeach
@endsection
