@extends('layouts.app')
@section('title', 'Correo electrónico')
@section('content')
<div class="head"><div><h1>Correo electrónico</h1>
    <p class="muted">Servidor de correo (SMTP) del portal. Con él activo, el portal envía los comprobantes de pago, el cierre diario y los avisos por correo.
        Sin activarlo, el correo no sale del servidor.</p></div>
    <span class="badge {{ $ready ? 'ok' : 'off' }}">{{ $ready ? 'Activo' : 'Sin configurar' }}</span></div>

<div class="grid g2" style="align-items:start">
    <form class="card" method="post" action="{{ route('integrations.mail.update') }}" autocomplete="off">
        @csrf @method('PUT')
        <h2>Servidor de salida (SMTP)</h2>
        <label class="check"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $settings->is_enabled))> Envío de correo activo</label>
        <div class="field"><label>Servidor</label><input name="host" value="{{ old('host', $settings->option('host')) }}" maxlength="190" placeholder="smtp.gmail.com · mail.suempresa.com"></div>
        <div class="grid g2">
            <div class="field"><label>Puerto</label><input name="port" type="number" min="1" max="65535" value="{{ old('port', $settings->option('port', 587)) }}" required></div>
            <div class="field"><label>Seguridad</label><select name="encryption">
                @foreach (\App\Integration\Mail\MailSettings::ENCRYPTIONS as $k => $label)
                    <option value="{{ $k }}" @selected(old('encryption', $settings->option('encryption', 'tls')) === $k)>{{ $label }}</option>
                @endforeach
            </select></div>
        </div>
        <div class="field"><label>Usuario</label><input name="username" value="{{ old('username', $settings->option('username')) }}" maxlength="190" autocomplete="off" placeholder="Normalmente, el mismo correo"></div>
        <div class="field"><label>Contraseña</label>
            <input name="password" type="password" autocomplete="new-password" maxlength="500" placeholder="{{ $settings->secret ? 'Guardada. Déjela vacía para conservarla.' : 'Contraseña o clave de aplicación' }}">
            <div class="muted small">Se guarda cifrada y no se vuelve a mostrar. En Gmail o Microsoft 365 use una «contraseña de aplicación».</div>
            @if ($settings->secret)<label class="check small"><input type="checkbox" name="clear_password" value="1"> Borrar la contraseña guardada</label>@endif</div>
        <div class="field"><label>Correo remitente</label><input name="from_address" type="email" value="{{ old('from_address', $settings->option('from_address')) }}" maxlength="190" placeholder="nomina@suempresa.com"></div>
        <div class="field"><label>Nombre del remitente</label><input name="from_name" value="{{ old('from_name', $settings->option('from_name', config('portalkn.company.name'))) }}" maxlength="120"></div>
        <div class="field"><label>Responder a (opcional)</label><input name="reply_to" type="email" value="{{ old('reply_to', $settings->option('reply_to')) }}" maxlength="190" placeholder="oficina@suempresa.com"></div>
        <button class="btn" type="submit">Guardar</button>
    </form>

    <div>
        <div class="card">
            <h2>Probar</h2>
            <form method="post" action="{{ route('integrations.mail.test') }}" style="display:flex;gap:8px">
                @csrf
                <input name="to" type="email" placeholder="Su correo" maxlength="190" required style="flex:1" value="{{ old('to', auth()->user()->email) }}">
                <button class="btn ghost" type="submit" @disabled(! $ready)>Enviar prueba</button>
            </form>
            <p class="muted small">Guarde primero; la prueba usa la configuración guardada.</p>
            <h2 style="margin-top:16px">Qué usa este correo</h2>
            <ul class="small" style="margin:0;padding-left:18px">
                <li><b>Comprobantes de pago</b>: Personal → Empleados → Comprobantes de pago, uno a uno o todos los de un período.</li>
                <li><b>Cierre diario</b>: el botón «Enviar por correo» del cierre.</li>
                <li><b>Avisos de la flotilla</b>: mantenimiento programado próximo o vencido.</li>
            </ul>
        </div>
        <div class="card">
            <h2>Últimos comprobantes enviados</h2>
            @if ($recent->isEmpty())
                <p class="muted small">Todavía no se ha enviado ninguno.</p>
            @else
                <table class="small">
                    <tr><th>Empleado</th><th>Concepto</th><th>Estado</th><th>Fecha</th></tr>
                    @foreach ($recent as $r)
                        <tr><td>{{ $r->employee?->fullName() ?? '—' }}<div class="muted">{{ $r->email ? \App\Domain\SelfService\PayslipMailer::shownEmail($r->email) : 'sin correo' }}</div></td><td>{{ $r->concept ?: $r->period }}</td>
                            <td><span class="badge {{ $r->status === 'sent' ? 'ok' : ($r->status === 'failed' ? 'bad' : 'off') }}">{{ $r->statusLabel() }}</span>
                                @if ($r->error)<div class="muted">{{ $r->error }}</div>@endif</td>
                            <td>{{ ($r->sent_at ?? $r->created_at)->format('d/m/Y h:i A') }}</td></tr>
                    @endforeach
                </table>
            @endif
        </div>
    </div>
</div>
@endsection
