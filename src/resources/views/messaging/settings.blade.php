@extends('layouts.app')
@section('title', 'WhatsApp')
@section('content')
<div class="head"><div><h1>WhatsApp</h1>
    <p class="muted">Mensajes a clientes desde las órdenes y las solicitudes del sitio. Sin configurar nada, el portal abre WhatsApp con el texto listo;
        con la Cloud API de Meta, el portal los envía solo.</p></div></div>

<div class="grid g2" style="align-items:start">
    <form class="card" method="post" action="{{ route('integrations.whatsapp.update') }}">
        @csrf @method('PUT')
        <h2>WhatsApp Business Platform (Cloud API)</h2>
        <label class="check"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $settings->is_enabled))> Envío por la API activo</label>
        <div class="field"><label>Phone Number ID</label><input name="phone_number_id" value="{{ old('phone_number_id', $settings->option('phone_number_id')) }}" maxlength="40" inputmode="numeric"></div>
        <div class="field"><label>Número de la empresa</label><input name="business_number" value="{{ old('business_number', $settings->option('business_number')) }}" maxlength="30" placeholder="809-000-0000"></div>
        <div class="field"><label>Token de acceso</label>
            <input name="access_token" type="password" autocomplete="new-password" maxlength="1000" placeholder="{{ $settings->maskedSecret() ? 'Guardado ('.$settings->maskedSecret().'). Déjelo vacío para conservarlo.' : 'Token permanente del usuario del sistema' }}">
            <div class="muted small">Se guarda cifrado y no se vuelve a mostrar.</div></div>
        <div class="field"><label>Versión de la API</label><input name="graph_version" value="{{ old('graph_version', $settings->option('graph_version', 'v23.0')) }}" maxlength="10"></div>
        <button class="btn" type="submit">Guardar</button>
    </form>

    <div class="card">
        <h2>Probar</h2>
        <form method="post" action="{{ route('integrations.whatsapp.test') }}" style="display:flex;gap:8px">
            @csrf
            <input name="to" placeholder="Su número de WhatsApp" maxlength="30" required style="flex:1">
            <button class="btn ghost" type="submit">Enviar prueba</button>
        </form>
        <p class="muted small">Envía la plantilla «hello_world» de Meta.</p>
        <h2 style="margin-top:16px">Cómo funciona</h2>
        <ul class="small" style="margin:0;padding-left:18px">
            <li><b>Abrir WhatsApp</b>: funciona siempre; el mensaje sale del WhatsApp del equipo.</li>
            <li><b>Enviar por la API</b>: Meta solo permite texto libre si el cliente escribió en las últimas 24 h; para escribir primero
                hace falta una plantilla aprobada en Meta (indique su nombre abajo).</li>
            <li>El aviso automático «Técnico en camino» se envía al marcar «En camino» si la API está activa y la plantilla tiene nombre de Meta.</li>
        </ul>
    </div>
</div>

<form class="card" method="post" action="{{ route('integrations.whatsapp.templates') }}">
    @csrf @method('PUT')
    <h2>Plantillas</h2>
    <p class="muted small" style="margin-top:0">Variables: {{ collect(\App\Models\MessageTemplate::VARIABLES)->map(fn ($v) => '{'.$v.'}')->implode(' ') }}</p>
    <table>
        <tr><th>Plantilla</th><th>Texto</th><th>Plantilla en Meta</th><th>Activa</th></tr>
        @foreach ($templates as $t)
            <tr>
                <td style="width:170px"><b>{{ $t->name }}</b>
                    @if ($t->key === 'en_camino')<label class="small" style="display:block;margin-top:6px"><input type="hidden" name="templates[{{ $t->id }}][auto]" value="0"><input type="checkbox" name="templates[{{ $t->id }}][auto]" value="1" @checked($t->auto)> Enviar sola al marcar «En camino»</label>@endif</td>
                <td><textarea name="templates[{{ $t->id }}][body]" rows="3" maxlength="1000" style="width:100%">{{ $t->body }}</textarea></td>
                <td style="width:190px"><input name="templates[{{ $t->id }}][meta_template]" value="{{ $t->meta_template }}" maxlength="120" placeholder="nombre_en_meta">
                    <input name="templates[{{ $t->id }}][meta_language]" value="{{ $t->meta_language }}" maxlength="10" style="width:70px;margin-top:4px"></td>
                <td style="width:60px"><input type="hidden" name="templates[{{ $t->id }}][active]" value="0"><input type="checkbox" name="templates[{{ $t->id }}][active]" value="1" @checked($t->active)></td>
            </tr>
        @endforeach
    </table>
    <button class="btn" type="submit" style="margin-top:10px">Guardar plantillas</button>
</form>

<div class="card">
    <h2>Bitácora</h2>
    <table>
        <tr><th>Fecha</th><th>Para</th><th>Forma</th><th>Mensaje</th><th>Estado</th><th>Por</th></tr>
        @forelse ($logs as $l)
            <tr><td class="small">{{ $l->created_at?->format('d/m/Y H:i') }}</td>
                <td class="mono small">{{ $l->recipient }}@if ($l->order)<div><a href="{{ route('orders.show', $l->order) }}">{{ $l->order->code }}</a></div>@endif</td>
                <td class="small">{{ $l->mode === 'api' ? 'API' : 'Abrió WhatsApp' }}</td>
                <td class="small">{{ \Illuminate\Support\Str::limit($l->body, 90) }}@if ($l->error)<div class="muted">{{ $l->error }}</div>@endif</td>
                <td><span class="badge {{ $l->status === 'failed' ? 'bad' : 'ok' }}">{{ ['sent' => 'Enviado', 'failed' => 'Falló', 'opened' => 'Abierto'][$l->status] ?? $l->status }}</span></td>
                <td class="small">{{ $l->user?->username ?? 'automático' }}</td></tr>
        @empty
            <tr><td colspan="6" class="muted">Aún no hay mensajes.</td></tr>
        @endforelse
    </table>
</div>
@endsection
