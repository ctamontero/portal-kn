<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Mapeo de elementos FTTH · Portal KN</title>
<link rel="icon" href="{{ asset('favicon.ico') }}">
<link rel="icon" type="image/png" sizes="192x192" href="{{ asset('img/icon-192.png') }}">
<link rel="apple-touch-icon" href="{{ asset('img/apple-touch-icon.png') }}">
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<style>
    * { box-sizing: border-box; }
    html, body { margin: 0; height: 100%; font-family: Inter, system-ui, Arial, sans-serif; color: #1d2433; background: #eef1f6; }
    #mp { position: fixed; inset: 0; display: flex; flex-direction: column; }
    #top { display: flex; gap: 8px; align-items: center; padding: 8px 10px; background: #0b2545; color: #fff; }
    #top a { color: #cfe3ff; text-decoration: none; font-size: 14px; white-space: nowrap; }
    #top b { flex: 1; font-size: 15px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #ctl { background: #fff; padding: 8px; box-shadow: 0 2px 8px rgba(0,0,0,.15); z-index: 1001; }
    .rec3 { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 6px; }
    .rb { border: 0; border-radius: 10px; padding: 10px 4px; font-size: 13.5px; font-weight: 700; color: #fff; cursor: pointer; line-height: 1.15; }
    .rb small { display: block; font-size: 10.5px; font-weight: 500; opacity: .9; }
    .rb[disabled] { opacity: .35; }
    .rb.go { background: #c62828; } .rb.pause { background: #f59e0b; } .rb.end { background: #263238; }
    .rb.go.on { background: #fff; color: #c62828; box-shadow: inset 0 0 0 2px #e53935; }
    .dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; background: #fff; margin-right: 5px; vertical-align: 0; }
    .on .dot { background: #e53935; animation: blink 1s infinite; }
    @keyframes blink { 50% { opacity: .15; } }
    #stat { font-size: 13px; font-weight: 600; margin: 7px 2px 2px; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
    #stat span { flex: 1; min-width: 160px; }
    #stat label { font-weight: 500; display: flex; gap: 4px; align-items: center; }
    .types { display: flex; gap: 8px; overflow-x: auto; padding: 7px 2px 5px; }
    .ty { flex: none; width: 58px; display: flex; flex-direction: column; align-items: center; gap: 3px; font-size: 10px; text-align: center; line-height: 1.1; cursor: pointer; color: #374151; }
    .ico { width: 36px; height: 36px; border-radius: 50%; color: #fff; font-weight: 700; font-size: 10px; display: flex; align-items: center; justify-content: center;
        border: 2px solid #fff; box-shadow: 0 1px 3px rgba(0,0,0,.4); }
    .ty.on .ico { outline: 3px solid #e53935; outline-offset: 2px; }
    .ty.on { color: #b71c1c; font-weight: 700; }
    .act { display: flex; gap: 8px; align-items: center; }
    .act .num { font-size: 12px; white-space: nowrap; }
    .act .num b { font-family: ui-monospace, monospace; font-size: 13px; }
    .btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 0; border-radius: 10px; padding: 10px 12px; font-size: 14px; font-weight: 600;
        background: #1e88e5; color: #fff; cursor: pointer; text-decoration: none; }
    .btn.ghost { background: #eef1f6; color: #1d2433; } .btn.green { background: #2e7d32; } .btn.red { background: #c62828; }
    .btn[disabled] { opacity: .45; }
    .place { flex: 1; font-size: 16px; padding: 13px; }
    .chip { border: 1px solid #cfd6e3; background: #fff; border-radius: 8px; padding: 2px 7px; font-size: 11px; cursor: pointer; }
    #map { flex: 1; min-height: 120px; }
    #sheet { position: fixed; left: 0; right: 0; bottom: 0; z-index: 1500; background: #fff; border-radius: 16px 16px 0 0; box-shadow: 0 -6px 26px rgba(0,0,0,.3);
        padding: 14px 14px calc(14px + env(safe-area-inset-bottom)); max-height: calc(100% - 50px); overflow: auto; display: none; }
    #sheet.open { display: block; }
    #shade { position: fixed; inset: 0; background: rgba(0,0,0,.35); z-index: 1400; display: none; }
    #shade.open { display: block; }
    .h { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; } .h b { flex: 1; font-size: 16px; }
    .x { border: 0; background: none; font-size: 22px; color: #6b7280; cursor: pointer; }
    .f label { display: block; font-size: 12px; color: #6b7280; margin: 8px 0 3px; }
    .f input, .f textarea { width: 100%; padding: 10px; border: 1px solid #cfd6e3; border-radius: 8px; font-size: 15px; font-family: inherit; }
    .row { display: flex; gap: 8px; flex-wrap: wrap; margin: 10px 0; } .row > .btn { flex: 1; }
    .note { font-size: 12.5px; color: #6b7280; margin: 6px 0; }
    .big { font-size: 15px; font-weight: 700; margin: 4px 0; }
    .ok { background: #e8f5e9; color: #1b5e20; padding: 10px; border-radius: 8px; font-size: 14px; }
    .pin { width: 28px; height: 28px; border-radius: 50%; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 9px;
        border: 2px solid #fff; box-shadow: 0 1px 4px rgba(0,0,0,.45); }
    .me { width: 16px; height: 16px; border-radius: 50%; background: #1e88e5; border: 3px solid #fff; box-shadow: 0 0 0 2px rgba(30,136,229,.4); }
    .lbl { background: rgba(255,255,255,.88); border: 0; box-shadow: none; font-size: 10px; font-weight: 700; padding: 0 3px; }
    #toast { position: fixed; left: 50%; transform: translateX(-50%); bottom: 18px; z-index: 1600; background: #1d2433; color: #fff; padding: 10px 14px; border-radius: 10px;
        font-size: 13px; display: none; max-width: 92vw; }
    #toast.err { background: #b71c1c; }
</style>
</head>
<body>
<div id="mp">
    <div id="top">
        @if ($config['map'])<a href="{{ $config['map'] }}">‹ Mapa FTTH</a>@endif
        <b>Mapeo de elementos FTTH</b>
        <a href="{{ $config['folder'] }}" title="Elementos y Recorridos FTTH">📁 Recorridos</a>
    </div>
    <div id="ctl">
        <div class="rec3">
            <button class="rb go" id="b-go"><span class="dot"></span><span id="b-go-t">Grabar recorrido</span></button>
            <button class="rb pause" id="b-pause" disabled>⏸ <span id="b-pause-t">Pausar recorrido</span></button>
            <button class="rb end" id="b-end" disabled>■ Finalizar recorrido</button>
        </div>
        <div id="stat"><span id="st">Toque «Grabar recorrido» para empezar.</span><label><input type="checkbox" id="follow" checked> Seguirme</label></div>
        <div class="types" id="types"></div>
        <div class="act">
            <span class="num"><span id="tl"></span><br>№ <b id="next"></b> <button class="chip" id="b-num">⚙</button></span>
            <button class="btn green place" id="b-place" disabled>📍 Colocar aquí</button>
            <button class="btn ghost" id="b-undo" title="Quitar el último">↶</button>
        </div>
    </div>
    <div id="map"></div>
</div>
<div id="shade"></div>
<div id="sheet"></div>
<div id="toast"></div>
<script type="application/json" id="mp-config">@json($config)</script>
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script src="{{ asset('js/ftth-export.js') }}?v={{ config('portalkn.version') }}"></script>
<script src="{{ asset('js/ftth-mapeo.js') }}?v={{ config('portalkn.version') }}"></script>
</body>
</html>
