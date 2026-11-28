<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ $c['company'] }} · Internet por fibra óptica</title>
<meta name="description" content="{{ $c['tagline'] }}">
<link rel="icon" href="{{ asset('img/logo-mark.png') }}">
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<style>
:root{--navy:#0b1f4d;--blue:#008dd4;--ink:#16213a;--muted:#5b6782;--line:#e3e8f2;--bg:#f4f7fb;--ok:#1f8a4c}
*{box-sizing:border-box}body{margin:0;font-family:Inter,system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;color:var(--ink);background:#fff;line-height:1.55}
a{color:var(--blue)}.wrap{max-width:1120px;margin:0 auto;padding:0 20px}
header.top{position:sticky;top:0;background:rgba(255,255,255,.96);backdrop-filter:blur(6px);border-bottom:1px solid var(--line);z-index:1000}
header.top .wrap{display:flex;align-items:center;justify-content:space-between;height:68px}
header.top img{height:40px}nav a{margin-left:20px;color:var(--ink);text-decoration:none;font-weight:600;font-size:15px}
.hero{background:linear-gradient(135deg,var(--navy),#123a8a 60%,var(--blue));color:#fff;padding:72px 0 80px}
.hero h1{font-size:clamp(30px,5vw,50px);line-height:1.1;margin:0 0 14px;max-width:760px}.hero p{font-size:19px;opacity:.92;max-width:640px;margin:0 0 26px}
.btn{display:inline-block;background:var(--blue);color:#fff;border:0;border-radius:10px;padding:13px 22px;font-weight:700;font-size:16px;text-decoration:none;cursor:pointer}
.btn.light{background:#fff;color:var(--navy)}.btn.ghost{background:transparent;border:2px solid #fff}
section{padding:64px 0}section.alt{background:var(--bg)}h2{font-size:30px;margin:0 0 8px;color:var(--navy)}.lead{color:var(--muted);margin:0 0 28px;font-size:17px}
.plans{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:18px}
.plan{background:#fff;border:1px solid var(--line);border-radius:16px;padding:24px;box-shadow:0 4px 18px rgba(11,31,77,.05)}
.plan h3{margin:0;font-size:20px}.plan .speed{font-size:34px;font-weight:800;color:var(--blue);margin:8px 0}.plan .price{font-weight:700;font-size:18px}.plan p{color:var(--muted);margin:8px 0 18px}
.grid2{display:grid;grid-template-columns:1.1fr .9fr;gap:28px;align-items:start}
#cov-map{height:380px;border-radius:14px;border:1px solid var(--line)}
.result{margin-top:12px;padding:14px 16px;border-radius:12px;background:#fff;border:1px solid var(--line);font-weight:600}
.result.ok{border-color:#a8dcbd;background:#effaf3;color:var(--ok)}.result.warn{border-color:#f1d491;background:#fff8e6;color:#8a5a00}.result.bad{border-color:#eec4c4;background:#fdf1f1;color:#a12b2b}
form .f{margin-bottom:12px}form label{display:block;font-weight:600;font-size:14px;margin-bottom:4px}
form input,form select,form textarea{width:100%;padding:11px 12px;border:1px solid #cfd7e6;border-radius:10px;font:inherit}
.card{background:#fff;border:1px solid var(--line);border-radius:16px;padding:24px}
.ok-box{background:#effaf3;border:1px solid #a8dcbd;color:var(--ok);padding:14px;border-radius:12px;font-weight:600;margin-bottom:14px}
.err{color:#a12b2b;font-size:14px;margin-bottom:10px}.hp{position:absolute;left:-9999px}
footer{background:var(--navy);color:#cfd8ee;padding:36px 0;font-size:14px}footer a{color:#fff}
.wa{position:fixed;right:18px;bottom:18px;background:#25d366;color:#fff;border-radius:50px;padding:13px 18px;font-weight:700;text-decoration:none;box-shadow:0 6px 18px rgba(0,0,0,.2);z-index:1000}
.banner{background:#fff3cd;color:#664d03;text-align:center;padding:8px;font-size:14px}
@media(max-width:860px){.grid2{grid-template-columns:1fr}nav a:not(.btn){display:none}}
</style>
</head>
<body>
@if (! $site->enabled)<div class="banner">Vista previa: el sitio está apagado y solo lo ve quien lo administra.</div>@endif
<header class="top"><div class="wrap">
    <a href="{{ route('site.home') }}"><img src="{{ asset('img/logo-liven.png') }}" alt="{{ $c['company'] }}"></a>
    <nav><a href="#planes">Planes</a><a href="#cobertura">Cobertura</a><a href="#solicitud">Solicitar</a>
        <a href="{{ route('login') }}">Empleados</a></nav>
</div></header>

<div class="hero"><div class="wrap">
    <h1>{{ $c['tagline'] }}</h1>
    <p>{{ $c['intro'] }}</p>
    <a class="btn light" href="#cobertura">¿Llegamos a su casa?</a>
    <a class="btn ghost" href="#solicitud" style="margin-left:8px">Solicitar servicio</a>
    @if ($c['services'])<p style="margin-top:28px;font-size:15px;opacity:.85">{{ $c['services'] }}</p>@endif
</div></div>

@if (! empty($c['plans']))
<section id="planes"><div class="wrap">
    <h2>Planes</h2><p class="lead">Velocidad real por fibra óptica, sin sorpresas.</p>
    <div class="plans">
        @foreach ($c['plans'] as $p)
            <div class="plan"><h3>{{ $p['name'] }}</h3><div class="speed">{{ $p['speed'] }}</div>
                @if ($p['price'])<div class="price">{{ $p['price'] }}</div>@endif
                <p>{{ $p['features'] }}</p>
                <a class="btn" href="#solicitud" onclick="document.getElementById('f-plan').value={{ json_encode($p['name']) }}">Lo quiero</a></div>
        @endforeach
    </div>
</div></section>
@endif

<section id="cobertura" class="alt"><div class="wrap grid2">
    <div>
        <h2>¿Hay cobertura en su casa?</h2><p class="lead">{{ $c['coverage_text'] }}</p>
        <div id="cov-map"></div>
    </div>
    <div class="card">
        <p style="margin-top:0">Toque su casa en el mapa o use su ubicación actual.</p>
        <button class="btn" type="button" id="cov-gps">Usar mi ubicación</button>
        <div id="cov-result" class="result" hidden></div>
    </div>
</div></section>

<section id="solicitud"><div class="wrap grid2">
    <div>
        <h2>Solicite su servicio</h2><p class="lead">Déjenos sus datos y le llamamos. También puede escribirnos por WhatsApp.</p>
        <p><b>Teléfono:</b> {{ $c['phone'] ?: '—' }}<br><b>Horario:</b> {{ $c['hours'] }}<br><b>Dirección:</b> {{ $c['address'] }}
            @if ($c['email'])<br><b>Correo:</b> <a href="mailto:{{ $c['email'] }}">{{ $c['email'] }}</a>@endif</p>
    </div>
    <div class="card">
        @if ($sent)<div class="ok-box">¡Recibimos su solicitud{{ $sent !== 'ok' ? ' ('.$sent.')' : '' }}! Le contactaremos pronto.</div>@endif
        @if ($errors->any())<div class="err">{{ $errors->first() }}</div>@endif
        <form method="post" action="{{ route('site.submit') }}">
            @csrf
            <input class="hp" type="text" name="website" tabindex="-1" autocomplete="off" aria-hidden="true">
            <input type="hidden" name="latitude" id="f-lat" value="{{ old('latitude') }}"><input type="hidden" name="longitude" id="f-lng" value="{{ old('longitude') }}">
            <div class="f"><label>¿Qué necesita?</label><select name="kind">@foreach (\App\Models\SiteRequest::KINDS as $k => $v)<option value="{{ $k }}" @selected(old('kind', 'service') === $k)>{{ $v }}</option>@endforeach</select></div>
            <div class="f"><label>Nombre</label><input name="name" required minlength="3" maxlength="120" value="{{ old('name') }}" autocomplete="name"></div>
            <div class="f"><label>Teléfono / WhatsApp</label><input name="phone" required maxlength="30" inputmode="tel" value="{{ old('phone') }}" autocomplete="tel"></div>
            <div class="f"><label>Dirección</label><input name="address" maxlength="500" value="{{ old('address') }}" autocomplete="street-address"></div>
            <div class="f"><label>Plan (opcional)</label><input name="plan" id="f-plan" maxlength="80" value="{{ old('plan') }}"></div>
            <div class="f"><label>Mensaje (opcional)</label><textarea name="message" rows="3" maxlength="2000">{{ old('message') }}</textarea></div>
            <p id="f-loc" style="font-size:13px;color:var(--muted)">{{ old('latitude') ? 'Ubicación marcada en el mapa.' : 'Si marca su casa en el mapa de cobertura, la enviamos con la solicitud.' }}</p>
            <button class="btn" type="submit">Enviar solicitud</button>
        </form>
    </div>
</div></section>

<footer><div class="wrap">
    <b>{{ $c['company'] }}</b>{{ $c['legal_name'] ? ' · '.$c['legal_name'] : '' }}<br>{{ $c['address'] }} · {{ $c['hours'] }}
    <div style="margin-top:8px;opacity:.7">© {{ date('Y') }} {{ $c['legal_name'] ?: $c['company'] }}</div>
</div></footer>

@php($wa = \App\Integration\WhatsApp\WhatsAppClient::normalize($c['whatsapp'] ?: $c['phone']))
@if ($wa)<a class="wa" href="https://wa.me/{{ $wa }}?text={{ rawurlencode('Hola, quiero información sobre el servicio de internet.') }}" target="_blank" rel="noopener">WhatsApp</a>@endif

<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script>
(function () {
    if (!window.L) { return; }
    var map = L.map('cov-map', { scrollWheelZoom: false }).setView(@json($center), {{ (int) $zoom }});
    L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}',
        { maxZoom: 19, attribution: 'Mapa © Esri', referrerPolicy: 'strict-origin-when-cross-origin' }).addTo(map);
    var marker = null, out = document.getElementById('cov-result');
    var token = document.querySelector('input[name=_token]').value;
    function check(lat, lng) {
        if (marker) { marker.setLatLng([lat, lng]); } else { marker = L.marker([lat, lng]).addTo(map); }
        map.setView([lat, lng], Math.max(map.getZoom(), 16));
        document.getElementById('f-lat').value = lat.toFixed(7); document.getElementById('f-lng').value = lng.toFixed(7);
        document.getElementById('f-loc').textContent = 'Ubicación marcada en el mapa.';
        out.hidden = false; out.className = 'result'; out.textContent = 'Consultando…';
        fetch(@json(route('site.coverage')), { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
            body: JSON.stringify({ lat: lat, lng: lng }), credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) { out.className = 'result ' + (j.status === 'available' ? 'ok' : (j.status === 'outside' ? 'bad' : 'warn')); out.textContent = j.message || 'No se pudo consultar.'; })
            .catch(function () { out.textContent = 'No se pudo consultar. Intente de nuevo.'; });
    }
    map.on('click', function (e) { check(e.latlng.lat, e.latlng.lng); });
    document.getElementById('cov-gps').addEventListener('click', function () {
        if (!navigator.geolocation) { out.hidden = false; out.textContent = 'Su navegador no permite ubicar.'; return; }
        navigator.geolocation.getCurrentPosition(function (p) { check(p.coords.latitude, p.coords.longitude); },
            function () { out.hidden = false; out.className = 'result warn'; out.textContent = 'No se pudo obtener su ubicación: toque su casa en el mapa.'; },
            { enableHighAccuracy: true, timeout: 12000 });
    });
})();
</script>
</body>
</html>
