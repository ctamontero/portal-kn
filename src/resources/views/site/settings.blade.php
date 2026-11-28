@extends('layouts.app')
@section('title', 'Sitio público')
@section('content')
@php($c = $site->content)
<div class="head"><div><h1>Sitio público</h1><p class="muted">Página de la empresa con planes, consulta de cobertura y formulario de solicitudes.</p></div>
<a class="btn ghost" href="{{ route('site.home') }}" target="_blank" rel="noopener">Ver el sitio</a></div>
<form class="card" method="post" action="{{ route('site.admin.settings.update') }}">
    @csrf @method('put')
    <label class="check"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked($site->enabled)> Sitio publicado (si no, solo lo ve quien lo administra)</label>
    <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
        <div class="field"><label>Nombre comercial</label><input name="company" required maxlength="80" value="{{ old('company', $c['company']) }}"></div>
        <div class="field"><label>Razón social</label><input name="legal_name" maxlength="120" value="{{ old('legal_name', $c['legal_name']) }}"></div>
    </div>
    <div class="field"><label>Frase principal</label><input name="tagline" required maxlength="160" value="{{ old('tagline', $c['tagline']) }}"></div>
    <div class="field"><label>Presentación</label><textarea name="intro" rows="2" maxlength="600">{{ old('intro', $c['intro']) }}</textarea></div>
    <div class="field"><label>Servicios</label><input name="services" maxlength="300" value="{{ old('services', $c['services']) }}"></div>
    <div class="field"><label>Texto de cobertura</label><input name="coverage_text" maxlength="300" value="{{ old('coverage_text', $c['coverage_text']) }}"></div>
    <div class="grid" style="grid-template-columns:1fr 1fr 1fr;gap:10px">
        <div class="field"><label>Teléfono</label><input name="phone" maxlength="30" value="{{ old('phone', $c['phone']) }}"></div>
        <div class="field"><label>WhatsApp</label><input name="whatsapp" maxlength="30" value="{{ old('whatsapp', $c['whatsapp']) }}"></div>
        <div class="field"><label>Correo</label><input name="email" type="email" maxlength="190" value="{{ old('email', $c['email']) }}"></div>
    </div>
    <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
        <div class="field"><label>Dirección</label><input name="address" maxlength="200" value="{{ old('address', $c['address']) }}"></div>
        <div class="field"><label>Horario</label><input name="hours" maxlength="120" value="{{ old('hours', $c['hours']) }}"></div>
    </div>
    <h2>Planes</h2>
    <table>
        <tr><th>Nombre</th><th>Velocidad</th><th>Precio</th><th>Detalle</th></tr>
        @php($plans = array_pad($c['plans'] ?? [], 6, ['name' => '', 'speed' => '', 'price' => '', 'features' => '']))
        @foreach ($plans as $i => $p)
            <tr><td><input name="plans[{{ $i }}][name]" maxlength="60" value="{{ $p['name'] }}"></td>
                <td><input name="plans[{{ $i }}][speed]" maxlength="40" value="{{ $p['speed'] }}"></td>
                <td><input name="plans[{{ $i }}][price]" maxlength="40" value="{{ $p['price'] }}" placeholder="RD$ 0/mes"></td>
                <td><input name="plans[{{ $i }}][features]" maxlength="200" value="{{ $p['features'] }}"></td></tr>
        @endforeach
    </table>
    <p class="muted small">Deje el nombre vacío para quitar un plan.</p>
    <button class="btn" type="submit">Guardar</button>
</form>
@endsection
