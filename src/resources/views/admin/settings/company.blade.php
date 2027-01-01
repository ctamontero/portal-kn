@extends('layouts.app')
@section('title', 'Configuración · Empresa y contratos')
@section('content')
<div class="head"><div><h1>Empresa y contratos</h1>
    <p class="muted">Estos datos llenan el contrato de servicio de cada instalación, su resumen para el cliente y la hoja de servicio técnico de cada soporte.
        Al firmarse un documento, se guarda con los datos de ese día: cambiar algo aquí no altera los ya firmados.</p></div></div>
<form method="post" action="{{ route('admin.settings.company.update') }}">
    @csrf @method('PUT')
    <div class="card">
        <h2>La empresa</h2>
        <div class="grid g2">
            @foreach ([
                ['legal_name', 'Razón social', true], ['brand', 'Marca comercial', false], ['rnc', 'RNC', false], ['address', 'Domicilio (oficina)', false],
                ['city', 'Lugar de firma (ciudad o sector)', false], ['representative', 'Representante que firma por la empresa', false],
                ['representative_title', 'Cargo del representante', false], ['phone', 'Teléfono de servicio al cliente', false],
                ['whatsapp', 'WhatsApp de servicio al cliente', false], ['email', 'Correo de servicio al cliente', false],
                ['support_hours', 'Horario de soporte técnico', false], ['indotel', 'Contacto del INDOTEL que se muestra al cliente', false],
            ] as [$k, $label, $req])
                <div class="field"><label for="{{ $k }}">{{ $label }}</label>
                    <input id="{{ $k }}" name="{{ $k }}" value="{{ old($k, $c->{$k}) }}" @required($req) @if ($k === 'email') type="email" @endif></div>
            @endforeach
        </div>
    </div>
    <div class="card">
        <h2>Condiciones del contrato</h2>
        <div class="grid g4">
            <div class="field"><label for="default_billing_day">Día de pago por omisión</label>
                <select id="default_billing_day" name="default_billing_day">
                    <option value="1" @selected((int) old('default_billing_day', $c->default_billing_day) === 1)>Día 1 · servicio del 1 al fin de mes</option>
                    <option value="15" @selected((int) old('default_billing_day', $c->default_billing_day) === 15)>Día 15 · servicio del 15 al 14 del mes siguiente</option>
                </select></div>
            @foreach ([['install_cost', 'Costo de instalación (RD$)', '0.01'], ['install_meters', 'Metros de cable incluidos en la instalación', '1'],
                ['reconnection_fee', 'Cargo por reconexión (RD$)', '0.01'], ['suspend_after_days', 'Días de atraso antes de suspender', '1'],
                ['terminate_after_months', 'Meses de atraso para terminar el contrato', '1'], ['temp_suspension_fee', 'Cargo por ciclo en suspensión temporal (RD$)', '0.01'],
                ['deposit', 'Depósito por omisión (RD$, 0 = no se cobra)', '0.01']] as [$k, $label, $step])
                <div class="field"><label for="{{ $k }}">{{ $label }}</label>
                    <input id="{{ $k }}" name="{{ $k }}" type="number" min="0" step="{{ $step }}" required value="{{ old($k, $c->{$k}) }}"></div>
            @endforeach
        </div>
        <p class="muted small" style="margin:0">El día de pago se escoge en cada contrato: el 1 cubre del día 1 al último día del mes; el 15 cubre del 15 al 14 del mes siguiente.
            El depósito no puede pasar de una mensualidad (INDOTEL).</p>
    </div>
    <div class="card">
        <h2>Planes y tarifas</h2>
        <div class="field"><label for="plans">Un plan por línea: Nombre | bajada (Mbps) | subida (Mbps) | mensualidad (RD$)</label>
            <textarea id="plans" name="plans" rows="7" placeholder="Fibra Hogar 100 | 100 | 50 | 1800">{{ old('plans', $plans) }}</textarea></div>
        <p class="muted small" style="margin:0">Al llenar un contrato, el portal busca el plan que trae la orden de DomISP por su nombre y pone su velocidad y su precio;
            el técnico o la oficina pueden cambiarlo.</p>
    </div>
    <div class="card">
        <h2>En las órdenes</h2>
        <label style="display:flex;gap:8px;align-items:center"><input type="hidden" name="require_documents" value="0">
            <input type="checkbox" name="require_documents" value="1" @checked(old('require_documents', $c->require_documents))>
            El técnico debe llenar el contrato (instalaciones) o la hoja de servicio (soportes) antes de que el cliente firme</label>
        <p class="muted small" style="margin:6px 0 0">Actívelo cuando todos los técnicos tengan Kamsys Agents 1.26 o posterior. Mientras tanto, la oficina puede llenarlo desde la orden.</p>
    </div>
    <button class="btn" type="submit">Guardar</button>
</form>
@endsection
