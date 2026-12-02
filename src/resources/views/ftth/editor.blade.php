<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Registrar en la red · Portal KN</title>
<link rel="icon" href="{{ asset('favicon.ico') }}">
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<style>
    * { box-sizing: border-box; }
    html, body { margin: 0; height: 100%; font-family: Inter, system-ui, Arial, sans-serif; color: #1d2433; background: #eef1f6; }
    #ed { position: fixed; inset: 0; display: flex; flex-direction: column; }
    #ed-top { display: flex; gap: 8px; align-items: center; padding: 8px 10px; background: #0b2545; color: #fff; }
    #ed-top a { color: #cfe3ff; text-decoration: none; font-size: 14px; white-space: nowrap; }
    #ed-top b { font-size: 15px; flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #ed-top select { max-width: 46vw; padding: 6px; border-radius: 8px; border: 0; font-size: 13px; }
    #ed-map { flex: 1; min-height: 120px; }
    #ed-panel { background: #fff; border-top-left-radius: 16px; border-top-right-radius: 16px; box-shadow: 0 -4px 18px rgba(0,0,0,.15);
        padding: 12px 12px calc(12px + env(safe-area-inset-bottom)); max-height: 58vh; overflow: auto; }
    .ed-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(92px, 1fr)); gap: 8px; }
    .ed-type { border: 1px solid #dde3ee; background: #fff; border-radius: 12px; padding: 8px 4px; text-align: center; font-size: 12px; cursor: pointer; line-height: 1.2; }
    .ed-type:active, .ed-type.on { border-color: #1e88e5; background: #e8f2fd; }
    .ed-ico { display: inline-flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 50%; color: #fff;
        font-weight: 700; font-size: 11px; margin-bottom: 4px; border: 2px solid #fff; box-shadow: 0 1px 3px rgba(0,0,0,.35); }
    .ed-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 0; border-radius: 10px; padding: 11px 14px; font-size: 15px;
        font-weight: 600; background: #1e88e5; color: #fff; cursor: pointer; }
    .ed-btn.ghost { background: #eef1f6; color: #1d2433; }
    .ed-btn.red { background: #c62828; }
    .ed-btn[disabled] { opacity: .5; }
    .ed-row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin: 8px 0; }
    .ed-row > .ed-btn { flex: 1; }
    .ed-f { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
    .ed-f label { display: block; font-size: 12px; color: #6b7280; margin-bottom: 2px; }
    .ed-f input, .ed-f select, .ed-f textarea { width: 100%; padding: 9px; border: 1px solid #cfd6e3; border-radius: 8px; font-size: 15px; font-family: inherit; }
    .ed-f .full { grid-column: 1 / -1; }
    .ed-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    .ed-chip { border: 1px solid #cfd6e3; border-radius: 16px; padding: 6px 11px; font-size: 14px; background: #fff; cursor: pointer; }
    .ed-chip.on { background: #e53935; color: #fff; border-color: #e53935; }
    .ed-h { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
    .ed-h b { font-size: 16px; flex: 1; }
    .ed-note { font-size: 13px; color: #6b7280; margin: 4px 0; }
    .ed-ok { background: #e8f5e9; color: #1b5e20; padding: 8px 10px; border-radius: 8px; font-size: 14px; margin-bottom: 8px; }
    .ed-err { background: #fdecea; color: #b71c1c; padding: 8px 10px; border-radius: 8px; font-size: 14px; margin-bottom: 8px; }
    .ed-stat { font-size: 14px; font-weight: 600; }
    .ed-pin { width: 30px; height: 30px; border-radius: 50%; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 700;
        font-size: 10px; border: 2px solid #fff; box-shadow: 0 1px 4px rgba(0,0,0,.45); }
    .ed-pole { width: 12px; height: 12px; border-radius: 50%; background: #757575; border: 2px solid #fff; box-shadow: 0 0 2px rgba(0,0,0,.6); }
    .ed-vtx { width: 14px; height: 14px; border-radius: 50%; background: #fff; border: 3px solid #e53935; }
    .ed-vtx.snap { border-color: #2e7d32; background: #c8e6c9; }
    label.ed-sw { display: flex; gap: 8px; align-items: center; font-size: 14px; margin: 6px 0; }
    label.ed-sw input { width: 20px; height: 20px; }
</style>
</head>
<body>
<div id="ed">
    <div id="ed-top">
        @if (! $config['app'] && $config['canView'])<a href="{{ route('ftth.map') }}">‹ Mapa</a>@endif
        <b>Registrar en la red</b>
        <select id="ed-project" aria-label="Despliegue">
            <option value="">Sin despliegue</option>
            @foreach ($config['projects'] as $p)<option value="{{ $p['id'] }}">{{ $p['label'] }}</option>@endforeach
        </select>
    </div>
    <div id="ed-map"></div>
    <div id="ed-panel"><p class="ed-note">Cargando la red…</p></div>
</div>
<script type="application/json" id="ed-config">@json($config + ['csrf' => csrf_token(), 'docs' => route('ftth.docs')])</script>
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script src="{{ asset('js/ftth-editor.js') }}?v={{ config('portalkn.version') }}"></script>
</body>
</html>
