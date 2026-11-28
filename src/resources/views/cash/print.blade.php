{{-- 2.18 · Hoja del cierre diario: para imprimir y como cuerpo del correo (estilos en línea para que el correo se vea igual). --}}
@php($m = fn ($v) => number_format((float) $v, 2))
@php($td = 'padding:5px 8px;border-bottom:1px solid #e3e6ee;font-size:13px')
@php($num = $td.';text-align:right;font-family:Consolas,monospace')
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Cierre diario {{ $date->format('d/m/Y') }}</title>
    @unless ($email)
        <style>@media print{.no-print{display:none!important}body{margin:0}} @page{size:letter;margin:14mm}</style>
    @endunless
</head>
<body style="font-family:Helvetica,Arial,sans-serif;color:#1d2433;max-width:760px;margin:16px auto;padding:0 12px">
@unless ($email)
    <div class="no-print" style="display:flex;gap:8px;margin-bottom:14px">
        <button type="button" onclick="window.print()" style="padding:8px 14px;border:0;border-radius:6px;background:#173d91;color:#fff;font-size:14px;cursor:pointer">Imprimir</button>
        <a href="{{ route('cash.closing', ['fecha' => $date->toDateString()]) }}" style="padding:8px 14px;border:1px solid #c9cfdc;border-radius:6px;color:#1d2433;text-decoration:none;font-size:14px">Volver al cierre</a>
    </div>
@endunless

<table style="width:100%;border-collapse:collapse;border-bottom:2px solid #173d91;margin-bottom:14px">
    <tr>
        <td style="padding:0 0 10px">
            @unless ($email)<img src="{{ asset('img/logo-liven.png') }}" alt="" style="height:44px">@endunless
        </td>
        <td style="padding:0 0 10px;text-align:right">
            <div style="font-weight:bold;color:#173d91;font-size:15px">{{ config('portalkn.company.name') }}</div>
            <div style="font-size:12px;color:#5b6475">{{ config('portalkn.company.brand') }}@if (config('portalkn.company.rnc')) · RNC {{ config('portalkn.company.rnc') }}@endif</div>
        </td>
    </tr>
</table>

<h1 style="font-size:20px;margin:0 0 2px">Cierre diario de caja</h1>
<div style="font-size:13px;color:#5b6475;margin-bottom:14px">
    Turno del {{ $date->locale('es')->translatedFormat('l j \d\e F \d\e Y') }} ·
    @if ($closing->isClosed())
        Cuadre de {{ \App\Models\DailyClosing::fullName($closing->closer) ?? '—' }} el {{ $closing->closed_at?->format('d/m/Y H:i') }} · versión {{ $closing->version }}
        @if ($closing->isApproved()) · aprobado por {{ \App\Models\DailyClosing::fullName($closing->approver) }} el {{ $closing->approved_at?->format('d/m/Y H:i') }}@else · <b style="color:#a15c00">pendiente de aprobación</b>@endif
    @else
        <b style="color:#a15c00">Borrador (sin cerrar)</b>
    @endif
</div>

<table style="width:100%;border-collapse:collapse;margin-bottom:16px">
    <tr><td style="{{ $td }}">Ingresos en efectivo</td><td style="{{ $num }}">{{ $m($closing->cash_income) }}</td></tr>
    <tr><td style="{{ $td }}">Ingresos por transferencia</td><td style="{{ $num }}">{{ $m($closing->transfer_income) }}</td></tr>
    <tr><td style="{{ $td }};font-weight:bold">Ingresos totales</td><td style="{{ $num }};font-weight:bold">{{ $m($closing->gross_income) }}</td></tr>
    <tr><td style="{{ $td }}">Gastos de caja general @if ($closing->office_expenses_note)<div style="font-size:11px;color:#5b6475">{{ $closing->office_expenses_note }}</div>@endif</td><td style="{{ $num }}">{{ $m($closing->office_expenses) }}</td></tr>
    <tr><td style="{{ $td }}">Gastos de caja chica @if ($closing->petty_cash_note)<div style="font-size:11px;color:#5b6475">{{ $closing->petty_cash_note }}</div>@endif</td><td style="{{ $num }}">{{ $m($closing->petty_cash_expenses) }}</td></tr>
    <tr><td style="{{ $td }}">Combustible de la flotilla</td><td style="{{ $num }}">{{ $m($closing->fuel_expenses) }}</td></tr>
    <tr><td style="{{ $td }};font-weight:bold">Gastos totales</td><td style="{{ $num }};font-weight:bold">{{ $m($closing->total_expenses) }}</td></tr>
    <tr><td style="{{ $td }};font-weight:bold;font-size:15px;background:#f1f4fa">Balance</td><td style="{{ $num }};font-weight:bold;font-size:15px;background:#f1f4fa">RD$ {{ $m($closing->balance) }}</td></tr>
</table>

<table style="width:100%;border-collapse:collapse;margin-bottom:16px">
    <tr>
        <td style="{{ $td }};text-align:center"><b style="font-size:16px">{{ $closing->tickets_total }}</b><br><span style="font-size:11px;color:#5b6475">órdenes creadas</span></td>
        <td style="{{ $td }};text-align:center"><b style="font-size:16px">{{ $closing->tickets_closed }}</b><br><span style="font-size:11px;color:#5b6475">completadas</span></td>
        <td style="{{ $td }};text-align:center"><b style="font-size:16px">{{ $closing->tickets_opened }}</b><br><span style="font-size:11px;color:#5b6475">abiertas hoy</span></td>
        <td style="{{ $td }};text-align:center"><b style="font-size:16px">{{ $closing->tickets_pending }}</b><br><span style="font-size:11px;color:#5b6475">pendientes acumuladas</span></td>
    </tr>
</table>

<h2 style="font-size:15px;margin:0 0 6px">Combustible de la flotilla</h2>
@if ($closing->fuel_detail)
    <table style="width:100%;border-collapse:collapse;margin-bottom:16px">
        <tr style="background:#f1f4fa"><th style="{{ $td }};text-align:left">Hora</th><th style="{{ $td }};text-align:left">Vehículo</th><th style="{{ $td }};text-align:left">Chofer</th><th style="{{ $td }};text-align:right">Galones</th><th style="{{ $td }};text-align:right">Monto</th><th style="{{ $td }};text-align:left">Pago · estado</th></tr>
        @foreach ($closing->fuel_detail as $f)
            <tr><td style="{{ $td }}">{{ $f['time'] }}</td><td style="{{ $td }}">{{ $f['vehicle'] }}</td><td style="{{ $td }}">{{ $f['by'] }}</td>
                <td style="{{ $num }}">{{ number_format((float) $f['gallons'], 3) }}</td><td style="{{ $num }}">{{ $m($f['amount']) }}</td><td style="{{ $td }}">{{ $f['payment'] }} · {{ $f['status'] }}</td></tr>
        @endforeach
    </table>
@else
    <p style="font-size:13px;color:#5b6475;margin:0 0 16px">Sin cargas de combustible este día.</p>
@endif

<h2 style="font-size:15px;margin:0 0 6px">Novedades y observaciones</h2>
<div style="font-size:13px;line-height:1.55;white-space:pre-wrap;border:1px solid #e3e6ee;border-radius:6px;padding:10px;margin-bottom:16px">{{ $closing->fullNotes() ?: 'Sin novedades.' }}</div>

@php($pendingRows = $closing->pendingList())
<h2 style="font-size:15px;margin:0 0 6px">Tickets pendientes en DomISP ({{ count($pendingRows) }})</h2>
@if ($pendingRows)
    <table style="width:100%;border-collapse:collapse;margin-bottom:28px">
        <tr style="background:#f1f4fa"><th style="{{ $td }};text-align:left;width:70px">Ticket</th><th style="{{ $td }};text-align:left;width:150px">Cliente</th><th style="{{ $td }};text-align:left">Trabajo pendiente</th><th style="{{ $td }};text-align:left;width:90px">Situación</th></tr>
        @foreach ($pendingRows as $o)
            <tr><td style="{{ $td }}">#{{ $o['ticket'] }}</td><td style="{{ $td }}">{{ $o['client'] }}@if ($o['nic'])<br><span style="font-size:11px;color:#5b6475">NIC {{ $o['nic'] }}</span>@endif</td>
                <td style="{{ $td }}">{{ $o['work'] }}</td><td style="{{ $td }}{{ $o['overdue'] ? ';color:#a32d2d;font-weight:bold' : '' }}">{{ $o['situation'] }}</td></tr>
        @endforeach
    </table>
@else
    <p style="font-size:13px;color:#5b6475;margin:0 0 28px">Sin tickets pendientes.</p>
@endif

@unless ($email)
    <table style="width:100%;border-collapse:collapse;margin-top:40px">
        <tr>
            <td style="width:45%;font-size:13px;text-align:center;padding-bottom:4px;font-weight:bold">{{ \App\Models\DailyClosing::fullName($closing->closer) }}</td>
            <td style="width:10%"></td>
            <td style="width:45%;font-size:13px;text-align:center;padding-bottom:4px;font-weight:bold">{{ $closing->isApproved() ? \App\Models\DailyClosing::fullName($closing->approver) : '' }}</td>
        </tr>
        <tr>
            <td style="border-top:1px solid #1d2433;padding-top:4px;font-size:12px;text-align:center">Preparado por</td>
            <td></td>
            <td style="border-top:1px solid #1d2433;padding-top:4px;font-size:12px;text-align:center">Revisado y aprobado por</td>
        </tr>
    </table>
@endunless
<p style="font-size:11px;color:#8a92a3;margin-top:24px">Portal KN · generado el {{ now()->format('d/m/Y H:i') }}</p>
</body>
</html>
