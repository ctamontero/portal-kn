@extends('layouts.app')
@php($isContract = $draft['kind'] === 'contract')
@php($doc = $order->document)
@section('title', ($isContract ? 'Contrato' : 'Hoja de servicio').' · '.$order->code)
@section('content')
<div class="head"><div>
    <h1>{{ $isContract ? 'Contrato de servicio' : 'Hoja de servicio técnico' }} @if ($doc)<span class="badge">{{ $doc->number }}</span>@endif</h1>
    <p class="muted">Orden <a href="{{ route('orders.show', $order) }}">{{ $order->code }}</a> · {{ $order->client_name }}
        @if ($order->nic)· NIC {{ $order->nic }} · <a href="{{ route('orders.client-documents', $order->nic) }}">documentos del cliente</a>@endif</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        @if ($isContract)
            <a class="btn ghost" target="_blank" href="{{ route('orders.document.pdf', [$order, 'doc' => 'contract']) }}">📄 Contrato (PDF)</a>
            <a class="btn ghost" target="_blank" href="{{ route('orders.document.pdf', [$order, 'doc' => 'summary']) }}">📄 Resumen para el cliente</a>
        @else
            <a class="btn ghost" target="_blank" href="{{ route('orders.document.pdf', [$order, 'doc' => 'support']) }}">📄 Hoja de servicio (PDF)</a>
        @endif
    </div></div>

@error('document')<div class="alert bad">{{ $message }}</div>@enderror
<div class="card small" style="display:flex;gap:18px;flex-wrap:wrap">
    <div><b>Estado:</b> {{ ! $doc ? 'sin llenar' : ($draft['complete'] ? 'datos completos' : 'faltan datos obligatorios') }}</div>
    <div><b>Firma del cliente:</b> {{ $order->signature_path ? 'firmó '.$order->signer_name.' el '.$order->signed_at?->format('d/m/Y h:i A') : ($order->client_absent_reason ? 'cliente no presente' : 'pendiente (se toma en «Subir evidencias»)') }}</div>
    @if ($doc?->sent_at)<div><b>Enviado:</b> {{ $doc->sent_to }} el {{ $doc->sent_at->format('d/m/Y h:i A') }}</div>@endif
</div>

<form method="post" action="{{ route('orders.document.update', $order) }}">
    @csrf @method('PUT')
    <fieldset @disabled(! $canEdit) style="border:0;padding:0;margin:0">
    @if ($isContract)
        <div class="card">
            <h2>Cliente</h2>
            <p class="muted small" style="margin-top:0">Nombre, teléfono y dirección vienen de la orden (DomISP): {{ $order->client_name }} · {{ $order->client_phone ?: 'sin teléfono' }} · {{ $order->address ?: 'sin dirección' }}.</p>
            <div class="grid g4">
                <div class="field"><label for="id_number">Cédula, pasaporte o RNC *</label><input id="id_number" name="id_number" required value="{{ old('id_number', $d['id_number']) }}" placeholder="001-0000000-0"></div>
                <div class="field"><label for="email">Correo</label><input id="email" name="email" type="email" value="{{ old('email', $d['email']) }}"></div>
                <div class="field"><label for="phone_alt">Teléfono alterno</label><input id="phone_alt" name="phone_alt" value="{{ old('phone_alt', $d['phone_alt']) }}"></div>
                <div class="field"><label for="customer_type">Tipo de cliente</label><select id="customer_type" name="customer_type">
                    @foreach (['Residencial', 'Comercial'] as $o)<option @selected(old('customer_type', $d['customer_type']) === $o)>{{ $o }}</option>@endforeach</select></div>
                <div class="field"><label for="property">Inmueble</label><select id="property" name="property">
                    @foreach (['Propio', 'Alquilado con autorización del propietario'] as $o)<option @selected(old('property', $d['property']) === $o)>{{ $o }}</option>@endforeach</select></div>
            </div>
        </div>
        <div class="card">
            <h2>Plan y pago</h2>
            <div class="grid g4">
                <div class="field"><label for="plan_pick">Plan del catálogo</label>
                    <select id="plan_pick" onchange="if(this.value){const p=JSON.parse(this.value);plan_name.value=p.name;plan_down.value=p.down;plan_up.value=p.up;plan_price.value=p.price}">
                        <option value="">— escoger —</option>
                        @foreach ($draft['plans'] as $p)<option value="{{ json_encode($p) }}" @selected($p['name'] === old('plan_name', $d['plan_name']))>{{ $p['name'] }} · {{ $p['down'] }}/{{ $p['up'] }} Mbps · RD${{ number_format($p['price'], 2) }}</option>@endforeach
                    </select></div>
                <div class="field"><label for="plan_name">Plan *</label><input id="plan_name" name="plan_name" required value="{{ old('plan_name', $d['plan_name']) }}"></div>
                <div class="field"><label for="plan_down">Bajada (Mbps)</label><input id="plan_down" name="plan_down" type="number" min="0" value="{{ old('plan_down', $d['plan_down']) }}"></div>
                <div class="field"><label for="plan_up">Subida (Mbps)</label><input id="plan_up" name="plan_up" type="number" min="0" value="{{ old('plan_up', $d['plan_up']) }}"></div>
                <div class="field"><label for="plan_price">Mensualidad (RD$) *</label><input id="plan_price" name="plan_price" type="number" min="0" step="0.01" required value="{{ old('plan_price', $d['plan_price']) }}"></div>
                <div class="field"><label for="billing_day">Día de pago *</label><select id="billing_day" name="billing_day">
                    <option value="1" @selected((int) old('billing_day', $d['billing_day']) === 1)>Día 1 · servicio del 1 al fin de mes</option>
                    <option value="15" @selected((int) old('billing_day', $d['billing_day']) === 15)>Día 15 · servicio del 15 al 14 del mes siguiente</option></select></div>
                <div class="field"><label for="install_cost">Costo de instalación (RD$)</label><input id="install_cost" name="install_cost" type="number" min="0" step="0.01" value="{{ old('install_cost', $d['install_cost']) }}"></div>
                <div class="field"><label for="discount">Descuento en instalación o equipos (RD$)</label><input id="discount" name="discount" type="number" min="0" step="0.01" value="{{ old('discount', $d['discount']) }}"></div>
                <div class="field"><label for="min_term">Plazo mínimo por el descuento (meses)</label><input id="min_term" name="min_term" type="number" min="0" max="24" value="{{ old('min_term', $d['min_term']) }}"></div>
                <div class="field"><label for="deposit">Depósito (RD$)</label><input id="deposit" name="deposit" type="number" min="0" step="0.01" value="{{ old('deposit', $d['deposit']) }}"></div>
            </div>
            <p class="muted small" style="margin:0">Sin descuento no hay plazo mínimo (INDOTEL). El depósito no puede pasar de una mensualidad.</p>
        </div>
        <div class="card">
            <h2>Instalación (Anexo A)</h2>
            <div class="grid g4">
                <div class="field"><label for="technology">Tecnología</label><select id="technology" name="technology">
                    @foreach (['Fibra óptica (FTTH)', 'Radioenlace'] as $o)<option @selected(old('technology', $d['technology']) === $o)>{{ $o }}</option>@endforeach</select></div>
                @foreach ([['nap', 'Caja NAP o punto de acceso'], ['port', 'Puerto'], ['meters', 'Metros de cable'], ['power', 'Potencia óptica (dBm)'],
                    ['speed_down', 'Prueba: bajada (Mbps)'], ['speed_up', 'Prueba: subida (Mbps)'], ['wifi', 'Nombre de la red Wi-Fi']] as [$k, $label])
                    <div class="field"><label for="{{ $k }}">{{ $label }}</label><input id="{{ $k }}" name="{{ $k }}" value="{{ old($k, $d[$k]) }}"></div>
                @endforeach
            </div>
            <div class="field"><label for="extra_work">Trabajos adicionales aprobados por el cliente y su costo</label><input id="extra_work" name="extra_work" value="{{ old('extra_work', $d['extra_work']) }}"></div>
            <h3 style="margin:10px 0 6px">Equipos en comodato</h3>
            @php($eq = array_pad(old('equipment', $d['equipment']), 3, ['type' => '', 'model' => '', 'serial' => '', 'state' => 'Nuevo', 'value' => '']))
            <table class="small"><tr><th>Equipo</th><th>Marca y modelo</th><th>Serie o MAC</th><th>Estado</th><th>Reposición (RD$)</th></tr>
                @foreach ($eq as $i => $e)
                    <tr><td><input name="equipment[{{ $i }}][type]" value="{{ $e['type'] }}" placeholder="ONU / Router"></td>
                        <td><input name="equipment[{{ $i }}][model]" value="{{ $e['model'] }}"></td>
                        <td><input name="equipment[{{ $i }}][serial]" value="{{ $e['serial'] }}"></td>
                        <td><select name="equipment[{{ $i }}][state]">@foreach (['Nuevo', 'Usado en buen estado'] as $o)<option @selected($e['state'] === $o)>{{ $o }}</option>@endforeach</select></td>
                        <td><input name="equipment[{{ $i }}][value]" value="{{ $e['value'] }}" type="number" min="0" step="0.01"></td></tr>
                @endforeach
            </table>
        </div>
        <div class="card">
            <h2>Autorizaciones del cliente (Ley 172-13)</h2>
            <label style="display:flex;gap:8px;align-items:center"><input type="hidden" name="consent_notices" value="0"><input type="checkbox" name="consent_notices" value="1" @checked(old('consent_notices', $d['consent_notices']))> Recibir avisos de servicio por WhatsApp, SMS y correo</label>
            <label style="display:flex;gap:8px;align-items:center"><input type="hidden" name="consent_promos" value="0"><input type="checkbox" name="consent_promos" value="1" @checked(old('consent_promos', $d['consent_promos']))> Recibir promociones</label>
        </div>
    @else
        <div class="card">
            <h2>Servicio técnico</h2>
            <div class="field"><label for="problem">Falla reportada</label><textarea id="problem" name="problem" rows="2">{{ old('problem', $d['problem']) }}</textarea></div>
            <div class="field"><label for="diagnosis">Diagnóstico *</label><textarea id="diagnosis" name="diagnosis" rows="2" required>{{ old('diagnosis', $d['diagnosis']) }}</textarea></div>
            <div class="field"><label for="work_done">Trabajo realizado *</label><textarea id="work_done" name="work_done" rows="3" required>{{ old('work_done', $d['work_done']) }}</textarea></div>
            <div class="grid g4">
                <div class="field"><label for="replaced">Equipos o materiales cambiados</label><input id="replaced" name="replaced" value="{{ old('replaced', $d['replaced']) }}"></div>
                <div class="field"><label for="result">Resultado</label><select id="result" name="result">@foreach ($draft['results'] as $o)<option @selected(old('result', $d['result']) === $o)>{{ $o }}</option>@endforeach</select></div>
                <div class="field"><label for="power">Potencia óptica (dBm)</label><input id="power" name="power" value="{{ old('power', $d['power']) }}"></div>
                <div class="field"><label for="speed_down">Prueba: bajada (Mbps)</label><input id="speed_down" name="speed_down" value="{{ old('speed_down', $d['speed_down']) }}"></div>
                <div class="field"><label for="speed_up">Prueba: subida (Mbps)</label><input id="speed_up" name="speed_up" value="{{ old('speed_up', $d['speed_up']) }}"></div>
                <div class="field"><label for="cost">Costo aprobado por el cliente (RD$)</label><input id="cost" name="cost" type="number" min="0" step="0.01" value="{{ old('cost', $d['cost']) }}"></div>
            </div>
            <div class="field"><label for="notes">Observaciones</label><input id="notes" name="notes" value="{{ old('notes', $d['notes']) }}"></div>
        </div>
    @endif
    </fieldset>
    @if ($canEdit)<button class="btn" type="submit">Guardar</button>@endif
</form>

@if ($office && $doc)
<div class="card" style="margin-top:16px">
    <h2>Enviar al cliente</h2>
    <p class="muted small" style="margin-top:0">{{ $isContract ? 'Se envía el resumen del contrato (y, si marca, el contrato completo).' : 'Se envía la hoja de servicio.' }} Mensaje: «{{ $message }}»</p>
    <div style="display:flex;gap:16px;flex-wrap:wrap">
        <form method="post" action="{{ route('orders.document.send', $order) }}" style="display:flex;gap:6px;align-items:end">@csrf
            <input type="hidden" name="channel" value="whatsapp">
            <div class="field" style="margin:0"><label>WhatsApp</label><input name="to" value="{{ $order->client_phone }}" required></div>
            @if ($isContract)<label class="small"><input type="checkbox" name="full" value="1"> contrato completo</label>@endif
            <button class="btn sm" type="submit" @disabled(! $whatsapp) title="{{ $whatsapp ? '' : 'La API de WhatsApp no está configurada' }}">Enviar por WhatsApp</button></form>
        <form method="post" action="{{ route('orders.document.send', $order) }}" style="display:flex;gap:6px;align-items:end">@csrf
            <input type="hidden" name="channel" value="email">
            <div class="field" style="margin:0"><label>Correo</label><input name="to" type="email" value="{{ $d['email'] ?? '' }}" required></div>
            @if ($isContract)<label class="small"><input type="checkbox" name="full" value="1" checked> contrato completo</label>@endif
            <button class="btn sm" type="submit" @disabled(! $mail)>Enviar por correo</button></form>
    </div>
    @unless ($whatsapp)<p class="muted small" style="margin:8px 0 0">Sin la API de WhatsApp: descargue el PDF y compártalo desde el WhatsApp de la empresa.</p>@endunless
</div>
@endif
@endsection
