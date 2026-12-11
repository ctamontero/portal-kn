@extends('layouts.app')
@section('title', 'Configuración · Órdenes y SLA')
@section('content')
<div class="head"><div><h1>Órdenes y SLA</h1>
    <p class="muted">El plazo (SLA) de cada orden empieza a contar cuando el técnico marca «En camino» y se pausa mientras está pospuesta.
        El plazo de cada tipo se cambia en <a href="{{ route('integrations.domisp') }}">Integración DomISP</a>.</p></div></div>
<form method="post" action="{{ route('admin.settings.orders.update') }}">
    @csrf @method('PUT')
    <div class="card">
        <h2>Alertas</h2>
        <div class="grid g2">
            <div class="field"><label for="unstarted_hours">Alerta «sin salir»: orden asignada sin marcar «En camino» por más de (horas)</label>
                <input id="unstarted_hours" name="unstarted_hours" type="number" min="1" max="72" required value="{{ old('unstarted_hours', $settings->unstarted_hours) }}"></div>
            <div class="field"><label for="reminder_minutes">Recordar al técnico y a la secretaría cada (minutos)</label>
                <input id="reminder_minutes" name="reminder_minutes" type="number" min="1" max="120" required value="{{ old('reminder_minutes', $settings->reminder_minutes) }}"></div>
        </div>
        <label style="display:flex;gap:8px;align-items:center"><input type="hidden" name="business_hours_only" value="0">
            <input type="checkbox" name="business_hours_only" value="1" @checked($settings->business_hours_only)>
            Contar las horas y avisar solo en horario laboral (horario del técnico o el de la empresa; los feriados no cuentan)</label>
        <p class="muted small" style="margin:6px 0 0">Horario de la empresa: {{ $schedule?->summary() ?? 'sin horario registrado (se cuentan horas corridas)' }}.
            Se cambia en <a href="{{ route('attendance.settings') }}">Ponchador y asistencia</a>.</p>
        <p class="muted small" style="margin:6px 0 0">Las órdenes vencidas llevan 🚩 debajo de «vencida». El técnico recibe el aviso en su teléfono;
            la secretaría lo ve en el portal (abajo a la derecha).</p>
    </div>
    <div class="card">
        <h2>Encuesta de satisfacción</h2>
        <label style="display:flex;gap:8px;align-items:center"><input type="hidden" name="survey_enabled" value="0">
            <input type="checkbox" name="survey_enabled" value="1" @checked($settings->survey_enabled)>
            Al completarse una orden, la secretaría llama al cliente y hace la encuesta; después cierra la orden (y el ticket en DomISP, con el resultado en el comentario)</label>
        <div class="field" style="margin-top:10px;max-width:420px"><label for="survey_close_hours">Si no se hace en este plazo, la orden queda sin encuesta y se puede cerrar (horas)</label>
            <input id="survey_close_hours" name="survey_close_hours" type="number" min="1" max="168" value="{{ old('survey_close_hours', $settings->survey_close_hours) }}"></div>
        <p class="muted small" style="margin:0">Preguntas cerradas: sí/no, y de 1 (pésimo) a 5 (excelente). Sí vale 5 y no vale 1; el promedio es la puntuación
            del técnico (y de su compañero de brigada) en Desempeño. Si el cliente no contesta 2 veces o no quiere responder, se puede cerrar sin encuesta. Cierran la orden la secretaría, el encargado y los superusuarios (permiso «Cerrar las órdenes» en Roles y permisos).</p>
    </div>
    <div class="card">
        <h2>Actualizar caja NAP al cerrar la orden</h2>
        <div class="field" style="max-width:520px"><label for="nap_check_mode">En el paso «Completar orden», el técnico…</label>
            <select id="nap_check_mode" name="nap_check_mode">
                @foreach (['optional' => 'puede actualizar la caja NAP (opcional)', 'required' => 'debe actualizar la caja NAP antes de completar (si hay una caja registrada)', 'off' => 'no ve la opción'] as $k => $label)
                    <option value="{{ $k }}" @selected(old('nap_check_mode', $settings->nap_check_mode) === $k)>{{ $label }}</option>
                @endforeach
            </select></div>
        <p style="margin:6px 0 4px"><b>Qué puede actualizar el técnico</b></p>
        <input type="hidden" name="nap_check_fields[]" value="ports">
        @foreach (\App\Models\FtthNapCheck::FIELDS as $k => $label)
            <label style="display:flex;gap:8px;align-items:center"><input type="checkbox" name="nap_check_fields[]" value="{{ $k }}"
                @checked(in_array($k, $settings->napFields(), true)) @disabled($k === 'ports')> {{ $label }}{{ $k === 'ports' ? ' (siempre)' : '' }}</label>
        @endforeach
        <p class="muted small" style="margin:6px 0 0">Los puertos que el técnico ve ocupados o dañados y estaban libres en el portal se anotan solos. Si ve libre
            un puerto que el portal tiene con un cliente, no se suelta: queda en <a href="{{ route('ftth.nap-checks') }}">Revisiones de cajas NAP</a> para la oficina.</p>
    </div>
    <div class="card" style="padding:0">
        <h2 style="padding:12px 14px 0">Firma del cliente por tipo de orden</h2>
        <p class="muted small" style="padding:0 14px">Con la firma obligatoria, el técnico no puede pasar de «Evidencias» sin la firma del cliente
            (o sin marcar «Cliente no presente» con el motivo, que luego aprueba la oficina).</p>
        <table>
            <tr><th>Tipo</th><th>Plazo (SLA)</th><th style="text-align:center">Firma obligatoria</th></tr>
            @foreach ($types as $t)
                <tr>
                    <td><b>{{ $t->name }}</b>@unless ($t->is_active) <span class="badge off">inactivo</span>@endunless</td>
                    <td class="small">{{ $t->slaLabel() }}</td>
                    <td style="text-align:center"><input type="checkbox" name="types[{{ $t->id }}][requires_signature]" value="1" @checked($t->requires_signature) aria-label="Firma obligatoria en {{ $t->name }}"></td>
                </tr>
            @endforeach
        </table>
    </div>
    <div class="card"><button class="btn" type="submit">Guardar</button></div>
</form>
@endsection
