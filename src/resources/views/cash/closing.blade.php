@extends('layouts.app')
@section('title', 'Cierre diario')
@section('content')
@php($super = auth()->user()->isSuperuser())
@php($canReopen = $closing->exists && $closing->canBeReopenedBy(auth()->user()))
@php($waTo = preg_replace('/\D/', '', (string) config('portalkn.closing.whatsapp_to')))
@php($waText = \App\Domain\Cash\DailyClosingService::text($closing))
@php($locked = $closing->isClosed())
@php($canApprove = $closing->exists && $closing->canBeApprovedBy(auth()->user()))
<div class="head"><div><h1>Cierre diario</h1><p class="muted">Turno del {{ $date->locale('es')->translatedFormat('l j \d\e F \d\e Y') }}. Los totales se calculan solos. Al cerrarlo, un gerente, encargado o superusuario lo revisa y aprueba; aprobado, pasa al SICF.</p></div>
<div style="display:flex;gap:8px;align-items:center">
    <form method="get" action="{{ route('cash.closing') }}" style="display:flex;gap:6px"><input type="date" name="fecha" value="{{ $date->toDateString() }}" max="{{ today()->toDateString() }}"><button class="btn ghost sm" type="submit">Ver día</button></form>
    @if (auth()->user()->hasPermission('closing.reports'))<a class="btn ghost" href="{{ route('cash.closing.report') }}">Reportes</a>@endif
</div></div>

@if (($toApprove ?? collect())->isNotEmpty())
    <div class="alert warn">Cierres por aprobar:
        @foreach ($toApprove as $t)
            <a href="{{ route('cash.closing', ['fecha' => $t->report_date->toDateString()]) }}">{{ $t->report_date->format('d/m/Y') }}</a> <span class="muted">({{ \App\Models\DailyClosing::fullName($t->closer) }})</span>@if (! $loop->last) · @endif
        @endforeach
    </div>
@endif
<div class="grid g4">
    <div class="card stat"><b>{{ $closing->tickets_opened }}</b><span>Órdenes abiertas hoy (siguen activas)</span></div>
    <div class="card stat"><b>{{ $closing->tickets_closed }}</b><span>Órdenes completadas hoy</span></div>
    <div class="card stat"><b>{{ $closing->tickets_pending }}</b><span>Órdenes pendientes acumuladas</span></div>
    <div class="card stat"><b>{{ $closing->tickets_total }}</b><span>Órdenes creadas hoy</span></div>
</div>

<div class="grid g2">
<div class="card">
    <h2>Turno
        @if ($closing->isApproved())<span class="badge ok">Aprobado</span>@elseif ($closing->isReturned())<span class="badge bad">🚩 Devuelto para justificar</span>@elseif ($locked)<span class="badge warn">Cerrado · por aprobar</span>@else<span class="badge warn">{{ $closing->exists ? 'Borrador' : 'Sin guardar' }}</span>@endif
        @if ($locked)
            @if ($closing->inSicf())<span class="badge ok">En el SICF · {{ $closing->sicf_reference }}</span>@elseif ($closing->isApproved())<span class="badge">Listo para el SICF</span>@endif
        @endif
    </h2>
    @if ($locked)<p class="small muted">Cuadre de {{ \App\Models\DailyClosing::fullName($closing->closer) }} el {{ $closing->closed_at?->format('d/m/Y H:i') }} · versión {{ $closing->version }}
        @if ($closing->isApproved())<br>Revisado y aprobado por <b>{{ \App\Models\DailyClosing::fullName($closing->approver) }}</b> el {{ $closing->approved_at?->format('d/m/Y H:i') }}@if ($closing->approval_note) — {{ $closing->approval_note }}@endif @endif</p>@endif
    <form method="post" action="{{ route('cash.closing.save') }}" id="cierre">
        @csrf
        <input type="hidden" name="report_date" value="{{ $date->toDateString() }}">
        <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
            @foreach (['cash_income' => 'Ingresos en efectivo', 'transfer_income' => 'Ingresos por transferencia', 'office_expenses' => 'Gastos de caja general', 'petty_cash_expenses' => 'Gastos de caja chica'] as $f => $label)
                <div class="field"><label>{{ $label }}</label><input type="text" inputmode="decimal" name="{{ $f }}" data-m="{{ $f }}" value="{{ old($f, number_format((float) $closing->{$f}, 2, '.', '')) }}" @disabled($locked)></div>
            @endforeach
            @foreach (['office_expenses_note' => 'Justificación de los gastos de caja general', 'petty_cash_note' => 'Justificación de los gastos de caja chica'] as $f => $label)
                <div class="field"><label>{{ $label }}</label><textarea name="{{ $f }}" rows="3" maxlength="1000" placeholder="En qué se gastó, a quién se pagó, número de recibo o factura" @disabled($locked)>{{ old($f, $closing->{$f}) }}</textarea></div>
            @endforeach
        </div>
        <p class="small muted" style="margin:2px 0 8px">Al cerrar, cada gasto con monto debe llevar su justificación: el SICF la usa al contabilizarlo.</p>
        <table class="small" style="margin:6px 0 12px">
            <tr><td>Combustible de la flotilla <span class="muted">(automático, ver abajo)</span></td><td class="mono" id="t-fuel" data-fuel="{{ (float) $closing->fuel_expenses }}">{{ number_format($closing->fuel_expenses, 2) }}</td></tr>
            <tr><td>Ingresos totales</td><td class="mono" id="t-gross">{{ number_format($closing->gross_income, 2) }}</td></tr>
            <tr><td>Gastos totales</td><td class="mono" id="t-exp">{{ number_format($closing->total_expenses, 2) }}</td></tr>
            <tr><td><b>Balance</b></td><td class="mono"><b id="t-bal">{{ number_format($closing->balance, 2) }}</b></td></tr>
        </table>
        <div class="field"><label>Novedades y observaciones</label>
            @if ($closing->incidents_detail)
                <div class="small" style="border:1px solid var(--line, #e3e6ee);border-radius:6px;padding:8px 10px;margin-bottom:0">
                    <b>Incidentes reportados por los técnicos</b>
                    @foreach ($closing->incidents_detail as $i)
                        <div>• {{ $i['time'] }} · {{ $i['type'] }} · {{ $i['by'] }}: {{ $i['title'] }}@if ($i['text'] !== '') — <span class="muted">{{ $i['text'] }}</span>@endif ({{ $i['status'] }})</div>
                    @endforeach
                </div>
                <hr style="border:0;border-top:1px solid var(--line, #c9cfdc);margin:10px 0 12px">
            @endif
            <textarea name="notes" rows="4" maxlength="8000" @disabled($locked)>{{ old('notes', $closing->notes) }}</textarea></div>
        @unless ($locked)
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                <button class="btn ghost" name="action" value="save" type="submit">Guardar borrador</button>
                <button class="btn" name="action" value="close" type="submit" onclick="return confirm('¿Cerrar el turno? Podrá reabrirlo hoy hasta las 7:00 p. m.; después, solo un superusuario.')">Terminar y cerrar turno</button>
            </div>
        @endunless
    </form>
    @if ($closing->exists)
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:14px;padding-top:12px;border-top:1px solid var(--line, #e3e6ee)">
            <a class="btn ghost sm" href="{{ route('cash.closing.print', ['fecha' => $date->toDateString()]) }}" target="_blank">Imprimir reporte</a>
            <a class="btn ghost sm" href="{{ route('cash.closing.pdf', ['fecha' => $date->toDateString()]) }}" target="_blank">Ver PDF</a>
            <button class="btn ghost sm" type="button" id="wa-share"
                    data-pdf="{{ route('cash.closing.pdf', ['fecha' => $date->toDateString()]) }}" data-name="cierre-{{ $date->toDateString() }}.pdf"
                    data-wa="https://wa.me/{{ $waTo }}?text={{ rawurlencode($waText) }}">Compartir PDF por WhatsApp</button>
            <a class="btn ghost sm" href="https://wa.me/{{ $waTo }}?text={{ rawurlencode($waText) }}" target="_blank" rel="noopener">Solo el resumen por WhatsApp</a>
        </div>
        <p class="small muted" id="wa-help" style="margin:6px 0 0">En el teléfono, «Compartir PDF por WhatsApp» abre WhatsApp con el PDF y el resumen. En la computadora descarga el PDF y abre WhatsApp con el resumen: adjunte el archivo descargado.</p>
        @if (app(\App\Integration\WhatsApp\WhatsAppClient::class)->enabled())
            <details style="margin-top:10px"><summary>Enviar resumen y PDF por la API de WhatsApp</summary>
                <form method="post" action="{{ route('cash.closing.whatsapp') }}" style="display:flex;gap:6px;margin-top:6px;flex-wrap:wrap">
                    @csrf
                    <input type="hidden" name="report_date" value="{{ $date->toDateString() }}">
                    <input type="tel" name="to" maxlength="30" value="{{ old('to', config('portalkn.closing.whatsapp_to')) }}" placeholder="809 555 1234" style="max-width:180px">
                    <button class="btn sm" type="submit">Enviar</button>
                </form>
                <p class="small muted" style="margin:4px 0 0">Meta solo entrega mensajes libres si ese número escribió a la empresa en las últimas 24 horas.</p>
            </details>
        @endif
        <details style="margin-top:10px"><summary>Enviar por correo electrónico</summary>
            <p class="small muted" style="margin:6px 0 0">Va el reporte en el mensaje y el PDF adjunto.</p>
            <form method="post" action="{{ route('cash.closing.email') }}" style="display:grid;gap:6px;margin-top:6px">
                @csrf
                <input type="hidden" name="report_date" value="{{ $date->toDateString() }}">
                <input type="text" name="to" required maxlength="500" value="{{ old('to', config('portalkn.closing.email_to')) }}" placeholder="correo@ejemplo.com, otro@ejemplo.com">
                <button class="btn sm" type="submit">Enviar</button>
            </form>
        </details>
    @endif
    @if ($closing->return_reason)
        <div style="margin-top:14px;padding:10px;border:1px solid {{ $closing->isReturned() ? 'var(--bad, #c0392b)' : 'var(--line, #c9cfdc)' }};border-radius:8px">
            <b>🚩 {{ $closing->isReturned() ? 'Devuelto' : 'Fue devuelto' }} por {{ \App\Models\DailyClosing::fullName($closing->returner) }}</b>
            <span class="small muted">{{ $closing->returned_at?->format('d/m/Y H:i') }}@if ($closing->return_seen_at) · visto {{ $closing->return_seen_at->format('d/m/Y H:i') }}@endif</span>
            <div style="white-space:pre-wrap;margin:6px 0">{{ $closing->return_reason }}</div>
            @if ($closing->return_response)
                <div class="small"><b>Justificación de {{ \App\Models\DailyClosing::fullName($closing->closer) }}</b> ({{ $closing->responded_at?->format('d/m/Y H:i') }}):</div>
                <div style="white-space:pre-wrap">{{ $closing->return_response }}</div>
            @endif
            @if ($closing->canBeResentBy(auth()->user()))
                <form method="post" action="{{ route('cash.closing.resend') }}" style="display:grid;gap:6px;margin-top:8px">
                    @csrf @method('put')
                    <input type="hidden" name="report_date" value="{{ $date->toDateString() }}">
                    <label class="small">Su justificación (los montos no se pueden cambiar)</label>
                    <textarea name="response" rows="4" required minlength="10" maxlength="2000">{{ old('response') }}</textarea>
                    <button class="btn sm" type="submit">Reenviar con la justificación</button>
                </form>
            @elseif ($closing->isReturned())
                <p class="small muted" style="margin:6px 0 0">Esperando la justificación de {{ \App\Models\DailyClosing::fullName($closing->closer) }}.</p>
            @endif
        </div>
    @endif
    @if ($canApprove)
        <form method="post" action="{{ route('cash.closing.return') }}" style="display:grid;gap:6px;margin-top:14px;padding:10px;border:1px solid var(--line, #c9cfdc);border-radius:8px">
            @csrf @method('put')
            <b>Devolver para justificar</b>
            <span class="small muted">Vuelve a quien hizo el cuadre. No podrá cambiar montos: solo responder y reenviarlo.</span>
            <input type="hidden" name="report_date" value="{{ $date->toDateString() }}">
            <textarea name="reason" rows="3" required minlength="10" maxlength="2000" placeholder="Qué debe justificar o aclarar"></textarea>
            <button class="btn ghost sm" type="submit">Devolver al cuadre</button>
        </form>
        <form method="post" action="{{ route('cash.closing.approve') }}" style="display:grid;gap:6px;margin-top:14px;padding:10px;border:1px solid var(--line, #c9cfdc);border-radius:8px">
            @csrf @method('put')
            <b>Revisar y aprobar el cierre</b>
            <span class="small muted">Su nombre quedará como «Revisado por» en el reporte y el cierre pasará al SICF.@if ((int) $closing->closed_by === (int) auth()->id()) Usted hizo este cuadre: como superusuario puede aprobarlo y quedará anotado.@endif</span>
            <input type="hidden" name="report_date" value="{{ $date->toDateString() }}">
            <input type="text" name="note" maxlength="500" placeholder="Comentario (opcional)">
            <button class="btn sm" type="submit" onclick="return confirm('¿Aprobar el cierre del {{ $date->format('d/m/Y') }}?')">Aprobar cierre</button>
        </form>
    @elseif ($closing->status === 'closed' && auth()->user()->hasPermission('closing.approve') && (int) $closing->closed_by === (int) auth()->id())
        <p class="small muted" style="margin-top:12px">Usted hizo este cuadre: debe aprobarlo otro gerente, encargado o un superusuario.</p>
    @endif
    @if ($canReopen)
        <details style="margin-top:12px"><summary>Reabrir turno{{ $super ? ' (superusuario)' : ' (hoy, hasta las 7:00 p. m.)' }}</summary>
            <form method="post" action="{{ route('cash.closing.reopen') }}" style="display:grid;gap:6px;margin-top:6px">
                @csrf @method('put')
                <input type="hidden" name="report_date" value="{{ $date->toDateString() }}">
                <input type="text" name="reason" required minlength="5" maxlength="500" placeholder="Motivo (ej. faltó un depósito)">
                <button class="btn danger sm" type="submit">Reabrir</button>
            </form>
        </details>
    @endif
</div>
<div class="card">
    <h2>Últimos cierres</h2>
    <table class="small">
        <tr><th>Día</th><th>Balance</th><th>Estado</th></tr>
        @forelse ($recent as $r)
            <tr><td><a href="{{ route('cash.closing', ['fecha' => $r->report_date->toDateString()]) }}">{{ $r->report_date->format('d/m/Y') }}</a></td>
                <td class="mono">{{ number_format($r->balance, 2) }}</td>
                <td>@if ($r->isApproved())<span class="badge ok">Aprobado</span>@if ($r->inSicf()) <span class="badge ok">SICF</span>@endif @elseif ($r->isReturned())<span class="badge bad">Devuelto</span>@elseif ($r->isClosed())<span class="badge warn">Por aprobar</span>@else<span class="badge warn">Borrador</span>@endif</td></tr>
        @empty
            <tr><td colspan="3" class="muted">Aún no hay cierres.</td></tr>
        @endforelse
    </table>
    @php($pendingRows = $closing->pendingList())
    @if ($pendingRows)
        <h2 style="margin-top:14px">Tickets pendientes en DomISP ({{ count($pendingRows) }})</h2>
        <table class="small">
            <tr><th>Ticket</th><th>Cliente</th><th>Trabajo pendiente</th><th>Situación</th></tr>
            @foreach ($pendingRows as $o)
                <tr><td><a href="{{ route('orders.show', $o['id']) }}">#{{ $o['ticket'] }}</a></td>
                    <td>{{ $o['client'] }}@if ($o['nic'])<div class="muted">NIC {{ $o['nic'] }}</div>@endif</td>
                    <td>{{ $o['work'] }}</td>
                    <td>@if ($o['overdue'])<span class="badge bad">Vencida</span>@endif @if ($o['unassigned'])<span class="badge warn">Sin asignar</span>@else<div class="muted">{{ $o['technician'] }}</div>@endif @if ($o['due'])<div class="muted">vence {{ $o['due'] }}</div>@endif</td></tr>
            @endforeach
        </table>
    @endif
    @if ($closing->fuel_detail)
        <h2 style="margin-top:14px">Combustible de la flotilla</h2>
        <table class="small">
            <tr><th>Hora</th><th>Vehículo</th><th>Chofer</th><th>Monto</th><th>Estado</th></tr>
            @foreach ($closing->fuel_detail as $f)
                <tr><td>{{ $f['time'] }}</td><td>{{ $f['vehicle'] }}</td><td>{{ $f['by'] }}</td><td class="mono">{{ number_format((float) $f['amount'], 2) }}</td><td>{{ $f['payment'] }} · {{ $f['status'] }}</td></tr>
            @endforeach
        </table>
        <p class="small muted">Se suma solo a los gastos; no lo anote también en caja chica.</p>
    @endif
    @if ($events->isNotEmpty())
        <h2 style="margin-top:14px">Historial del día</h2>
        @foreach ($events as $e)
            <div class="small">{{ $e->created_at->format('d/m H:i') }} · {{ $e->label() }} · {{ $e->user?->label() ?? 'SICF' }}@if ($e->details) <span class="muted">— {{ $e->details }}</span>@endif</div>
        @endforeach
    @endif
</div>
</div>
<script>
(function () {
    var f = document.getElementById('cierre'); if (!f) return;
    function v(n) { var x = parseFloat((f.querySelector('[data-m="' + n + '"]').value || '0').replace(/RD\$|\$|\s|,/gi, '')); return isNaN(x) ? 0 : x; }
    function fmt(x) { return x.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }
    function calc() {
        var fuel = parseFloat(document.getElementById('t-fuel').getAttribute('data-fuel')) || 0;
        var g = v('cash_income') + v('transfer_income'), e = v('office_expenses') + v('petty_cash_expenses') + fuel;
        document.getElementById('t-gross').textContent = fmt(g); document.getElementById('t-exp').textContent = fmt(e); document.getElementById('t-bal').textContent = fmt(g - e);
    }
    f.addEventListener('input', calc);
})();
</script>
<script>
(function () {
    var b = document.getElementById('wa-share');
    if (!b) return;
    b.addEventListener('click', async function () {
        b.disabled = true;
        try {
            var r = await fetch(b.dataset.pdf, {credentials: 'same-origin'});
            if (!r.ok) throw new Error('pdf');
            var blob = await r.blob();
            var file = new File([blob], b.dataset.name, {type: 'application/pdf'});
            var text = decodeURIComponent(b.dataset.wa.split('?text=')[1] || '');
            if (navigator.canShare && navigator.canShare({files: [file]})) {
                await navigator.share({files: [file], text: text, title: b.dataset.name});
            } else {
                var a = document.createElement('a');
                a.href = URL.createObjectURL(blob); a.download = b.dataset.name;
                document.body.appendChild(a); a.click(); a.remove();
                window.open(b.dataset.wa, '_blank', 'noopener');
            }
        } catch (e) {
            if (e && e.name !== 'AbortError') window.open(b.dataset.wa, '_blank', 'noopener');
        } finally { b.disabled = false; }
    });
})();
</script>
@endsection
