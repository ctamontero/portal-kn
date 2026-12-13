{{-- 2.39 · Correo con el comprobante de pago adjunto --}}
<div style="font-family:Arial,Helvetica,sans-serif;font-size:14px;color:#1d2433;max-width:560px">
    <p style="margin:0 0 14px"><b style="color:#173d91;font-size:16px">{{ $company }}</b><br><span style="color:#5b6475">Kamsys Network</span></p>
    <p>Hola {{ $employee->first_name }}:</p>
    <p>Le enviamos su comprobante de pago de <b>{{ $concept }}</b>@if (! empty($p['pay_date'])), con fecha de pago {{ \Illuminate\Support\Carbon::parse($p['pay_date'])->format('d/m/Y') }}@endif.</p>
    <table style="border-collapse:collapse;margin:10px 0 16px">
        <tr><td style="padding:4px 14px 4px 0;color:#5b6475">Total bruto</td><td style="padding:4px 0;text-align:right">RD$ {{ number_format((float) ($p['gross'] ?? 0), 2) }}</td></tr>
        <tr><td style="padding:4px 14px 4px 0;color:#5b6475">Descuentos</td><td style="padding:4px 0;text-align:right">RD$ {{ number_format((float) ($p['deductions'] ?? 0), 2) }}</td></tr>
        <tr><td style="padding:6px 14px 4px 0;border-top:1px solid #ccd3df"><b>Neto pagado</b></td><td style="padding:6px 0 4px;border-top:1px solid #ccd3df;text-align:right"><b>RD$ {{ number_format((float) ($p['net'] ?? 0), 2) }}</b></td></tr>
    </table>
    <p>El comprobante va adjunto en PDF. Es un comprobante electrónico y no requiere firma: el código QR contiene sus datos, el monto pagado y el concepto.</p>
    <p style="color:#8a96a8;font-size:12px;margin-top:22px">Este correo lo envió el Portal KN. Si tiene alguna duda sobre su pago, consulte con la oficina.</p>
</div>
