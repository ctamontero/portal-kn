@extends('layouts.app')
@section('title', 'Evaluación pública')
@section('content')
<div class="head"><div><h1>Evaluación pública de candidatos</h1>
    <p class="muted">Página en internet donde los candidatos responden, sin entrar al portal y sin abrir puertos: el portal envía cada evaluación y recoge las respuestas cada minuto. La clave de puntuación nunca sale del portal.</p></div>
    <span class="badge {{ $ready ? 'ok' : 'off' }}">{{ $ready ? 'Activa' : 'Desactivada' }}</span></div>

<div class="grid g2" style="align-items:start">
    <form class="card" method="post" action="{{ route('recruitment.relay.update') }}">
        @csrf @method('PUT')
        <h2 style="margin-top:0">1. Dirección</h2>
        <div class="field"><label>Dirección de la página pública</label><input name="url" value="{{ old('url', $s->option('url', 'https://solucionesliven.com/seleccion')) }}" maxlength="190" placeholder="https://solucionesliven.com/seleccion"></div>
        <label class="check"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($s->is_enabled)> Usar la página pública para los enlaces nuevos</label>
        <p class="muted small">Actívela después de subir el paquete y de que «Probar conexión» salga bien.</p>
        <button class="btn" type="submit">Guardar</button>
    </form>
    <div class="card">
        <h2 style="margin-top:0">2. Paquete para el hosting</h2>
        <p class="small">Descargue el paquete y súbalo a cPanel como dice su LEEME: se crea la carpeta <b>seleccion</b>. Incluye la clave que comparte con el portal en <span class="mono">config.php</span>: no lo comparta.</p>
        <a class="btn" href="{{ route('recruitment.relay.package') }}">⬇ Descargar paquete</a>
        <form method="post" action="{{ route('recruitment.relay.rotate') }}" style="display:inline" onsubmit="return confirm('¿Generar una clave nueva? Tendrá que subir el config.php nuevo al hosting.')">@csrf
            <button class="btn ghost" type="submit">Generar clave nueva</button></form>
        <h2>3. Comprobar</h2>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="post" action="{{ route('recruitment.relay.test') }}">@csrf<button class="btn ghost" type="submit" @disabled(! $s->option('url') || ! $s->secret)>Probar conexión</button></form>
            <form method="post" action="{{ route('recruitment.relay.sync') }}">@csrf<button class="btn ghost" type="submit" @disabled(! $ready)>Sincronizar ahora</button></form>
        </div>
        <ul class="small" style="margin-top:12px">
            <li>Última sincronización: {{ $s->option('last_sync') ? \Illuminate\Support\Carbon::parse($s->option('last_sync'))->format('d/m/Y h:i:s A') : '—' }}</li>
            <li>Evaluaciones en la página pública: {{ $waiting }}</li>
            @if ($s->option('last_error'))<li style="color:var(--bad)">Último error ({{ \Illuminate\Support\Carbon::parse($s->option('last_error_at'))->format('d/m/Y h:i A') }}): {{ $s->option('last_error') }}</li>@endif
        </ul>
    </div>
</div>
@endsection
