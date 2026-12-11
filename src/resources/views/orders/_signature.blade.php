{{-- 2.32 · Firma del cliente: recuadro para firmar con el dedo, o «Cliente no presente» con el motivo. --}}
@php($sigState = $order->signatureState())
<div class="signature-box" style="margin-top:14px">
    <h3 style="margin:0 0 6px">Firma del cliente @if ($order->needsSignature())<span class="badge warn">obligatoria</span>@endif</h3>
    @if ($sigState === 'signed')
        <p style="margin:0 0 6px"><span class="badge ok">✔ Firmó</span> {{ $order->signer_name }} · {{ $order->signed_at?->format('d/m/Y h:i A') }}</p>
        <img src="{{ route('orders.signature.show', $order) }}" alt="Firma de {{ $order->signer_name }}" style="max-width:280px;width:100%;border:1px solid var(--line);border-radius:8px;background:#fff">
    @elseif (in_array($sigState, ['absent', 'approved'], true))
        <p style="margin:0"><span class="badge {{ $sigState === 'approved' ? 'ok' : 'warn' }}">{{ $sigState === 'approved' ? 'Aprobada sin firma' : 'Cliente no presente · por aprobar' }}</span></p>
        <p class="small" style="margin:6px 0 0">Motivo: {{ $order->client_absent_reason }}</p>
    @endif
    @if ($sigState !== 'signed' && $order->isOpen() && ($signable ?? false))
        <form method="post" action="{{ route('orders.signature', $order) }}" data-signature-form data-gps style="margin-top:8px">
            @csrf
            <div class="field"><label for="signer_name">Nombre de quien firma</label>
                <input id="signer_name" name="signer_name" type="text" required minlength="3" maxlength="120" value="{{ old('signer_name', $order->client_name) }}" autocomplete="off"></div>
            <canvas data-signature-pad width="600" height="220" style="width:100%;max-width:600px;height:180px;border:2px dashed var(--line);border-radius:10px;background:#fff;touch-action:none;display:block"></canvas>
            <input type="hidden" name="signature_data">
            <div style="display:flex;gap:8px;margin-top:8px;flex-wrap:wrap">
                <button class="btn ghost sm" type="button" data-signature-clear>Borrar</button>
                <button class="btn" type="submit" data-signature-save disabled>Guardar firma</button>
            </div>
            <p class="muted small" style="margin:4px 0 0">El cliente firma con el dedo dentro del recuadro.</p>
        </form>
        @if (! in_array($sigState, ['absent', 'approved'], true))
            <details style="margin-top:10px"><summary class="small" style="cursor:pointer">Cliente no presente (no puede firmar)</summary>
                <form method="post" action="{{ route('orders.client-absent', $order) }}" data-gps style="margin-top:8px">
                    @csrf @method('PUT')
                    <div class="field"><label for="absent_reason">Motivo</label>
                        <input id="absent_reason" name="reason" type="text" required minlength="5" maxlength="500" placeholder="Ej.: no había nadie; trabajo en el poste"></div>
                    <button class="btn ghost sm" type="submit">Continuar sin firma</button>
                    <p class="muted small">Tome también una foto del lugar. La oficina debe aprobar la orden sin firma.</p>
                </form>
            </details>
        @endif
    @endif
</div>
@once
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-signature-form]').forEach(form => {
        const c = form.querySelector('[data-signature-pad]'), ctx = c.getContext('2d'), save = form.querySelector('[data-signature-save]');
        let drawing = false, strokes = 0, last = null;
        const reset = () => { ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, c.width, c.height); strokes = 0; save.disabled = true; };
        reset();
        ctx.lineWidth = 3; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#111';
        const pos = e => { const r = c.getBoundingClientRect(); return [(e.clientX - r.left) * c.width / r.width, (e.clientY - r.top) * c.height / r.height]; };
        c.addEventListener('pointerdown', e => { drawing = true; last = pos(e); c.setPointerCapture(e.pointerId); e.preventDefault(); });
        c.addEventListener('pointermove', e => {
            if (!drawing) return;
            const p = pos(e); ctx.beginPath(); ctx.moveTo(last[0], last[1]); ctx.lineTo(p[0], p[1]); ctx.stroke(); last = p;
            if (++strokes > 8) save.disabled = false;
        });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(t => c.addEventListener(t, () => { drawing = false; }));
        form.querySelector('[data-signature-clear]').addEventListener('click', reset);
        form.addEventListener('submit', e => {
            if (strokes <= 8) { e.preventDefault(); alert('Pida al cliente que firme dentro del recuadro.'); return; }
            form.querySelector('[name=signature_data]').value = c.toDataURL('image/jpeg', 0.85);
        });
    });
});
</script>
@endonce
