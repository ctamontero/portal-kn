<form method="post" action="{{ $action }}" enctype="multipart/form-data" class="fuel-form">
    @csrf
    <input type="hidden" name="ai_confidence" value="{{ old('ai_confidence') }}">
    <div class="field"><label>Foto del comprobante</label><input type="file" name="receipt" accept="image/*" capture="environment" @if (! ($office ?? false)) required @endif>
        <button class="btn ghost sm" type="button" data-fuel-read="{{ route('fleet.fuel.read') }}" style="margin-top:6px">Leer comprobante con IA</button>
        <div class="small muted" data-fuel-status>Tome la foto y la IA llena lo que pueda leer; lo demás lo completa usted.</div>
        <ul class="small" data-fuel-checks style="margin:6px 0 0;padding-left:18px"></ul></div>
    <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
        <div class="field"><label>Kilometraje</label><input type="text" inputmode="numeric" name="odometer_km" value="{{ old('odometer_km', $vehicle->odometer_km) }}" required></div>
        <div class="field"><label>Galones</label><input type="text" inputmode="decimal" name="gallons" value="{{ old('gallons') }}" required></div>
        <div class="field"><label>Monto total (RD$)</label><input type="text" inputmode="decimal" name="amount" value="{{ old('amount') }}" required></div>
        <div class="field"><label>Pago</label><select name="payment"><option value="efectivo">Efectivo</option><option value="caja_chica" @selected(old('payment') === 'caja_chica')>Caja chica</option></select></div>
    </div>
    <div class="field"><label>Estación</label><input type="text" name="station" value="{{ old('station') }}" maxlength="120"></div>
    <details @if ($errors->hasAny(\App\Models\FuelLoad::RECEIPT_FIELDS)) open @endif data-fuel-more>
        <summary class="small" style="cursor:pointer;margin-bottom:8px">Datos del comprobante (NCF, RNC, ITBIS…)</summary>
        <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
            <div class="field"><label>Precio por galón</label><input type="text" inputmode="decimal" name="price_per_gallon" value="{{ old('price_per_gallon') }}"></div>
            <div class="field"><label>ITBIS</label><input type="text" inputmode="decimal" name="itbis" value="{{ old('itbis') }}"></div>
            <div class="field"><label>Combustible</label><input type="text" name="fuel_type" maxlength="60" value="{{ old('fuel_type') }}" placeholder="Gasolina Regular, Premium, Gasoil…"></div>
            <div class="field"><label>RNC de la estación</label><input type="text" inputmode="numeric" name="supplier_rnc" maxlength="13" value="{{ old('supplier_rnc') }}"></div>
            <div class="field"><label>NCF / e-NCF</label><input type="text" name="ncf" maxlength="15" value="{{ old('ncf') }}" placeholder="B0100000001 o E310000000001" style="text-transform:uppercase"></div>
            <div class="field"><label>Fecha del comprobante</label><input type="date" name="receipt_date" value="{{ old('receipt_date') }}" max="{{ now()->toDateString() }}"></div>
            <div class="field"><label>Código de seguridad (e-CF)</label><input type="text" name="security_code" maxlength="10" value="{{ old('security_code') }}"></div>
            <div class="field"><label>Forma de pago (comprobante)</label><input type="text" name="receipt_payment_method" maxlength="40" value="{{ old('receipt_payment_method') }}"></div>
        </div>
    </details>
    <button class="btn" type="submit">Registrar carga</button>
</form>
@once
<script>
// 2.12 · «Leer comprobante con IA»: el portal pasa la foto al SICF y llena lo que vuelva; lo que no se leyó queda vacío.
document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-fuel-read]');
    if (!btn) { return; }
    var form = btn.closest('form'), status = form.querySelector('[data-fuel-status]'), checks = form.querySelector('[data-fuel-checks]');
    var file = form.querySelector('input[name=receipt]').files[0];
    if (!file) { status.textContent = 'Primero elija o tome la foto del comprobante.'; return; }
    var fd = new FormData(); fd.append('receipt', file);
    btn.disabled = true; status.textContent = 'Leyendo el comprobante… (puede tardar hasta un minuto)'; checks.innerHTML = '';
    fetch(btn.getAttribute('data-fuel-read'), { method: 'POST', body: fd, credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': form.querySelector('input[name=_token]').value } })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (res) {
            if (!res.ok || !res.j.data) { status.textContent = (res.j.message || 'No se pudo leer.') + ' Complete los datos a mano.'; return; }
            var c = res.j.data.campos || {}, filled = 0;
            var map = { odometer_km: c.kilometraje, gallons: c.cantidad, amount: c.total, price_per_gallon: c.precio_unitario, itbis: c.itbis,
                fuel_type: c.combustible, station: c.estacion || c.proveedor_nombre, supplier_rnc: c.proveedor_rnc, ncf: c.ncf,
                receipt_date: c.fecha, security_code: c.codigo_seguridad, receipt_payment_method: c.forma_pago };
            Object.keys(map).forEach(function (name) {
                var input = form.querySelector('[name=' + name + ']');
                if (!input) { return; }
                var v = map[name];
                // Lo que no se leyó queda vacío (salvo el kilometraje, que conserva el último conocido)
                if (v === null || v === undefined || v === '') { if (name !== 'odometer_km') { input.value = ''; } return; }
                input.value = String(v); filled++;
            });
            form.querySelector('[name=ai_confidence]').value = res.j.data.confianza || '';
            form.querySelector('[data-fuel-more]').open = true;
            status.textContent = 'La IA llenó ' + filled + ' dato(s) (confianza ' + (res.j.data.confianza || '—') + '). Revise y complete lo que falte.';
            (res.j.data.verificaciones || []).forEach(function (v) {
                if (v.estado === 'ok') { return; }
                var li = document.createElement('li'); li.textContent = '⚠ ' + v.mensaje; checks.appendChild(li);
            });
        })
        .catch(function () { status.textContent = 'No se pudo leer. Complete los datos a mano.'; })
        .finally(function () { btn.disabled = false; });
});
</script>
@endonce
