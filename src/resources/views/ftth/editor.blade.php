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
    #ed-top { display: flex; gap: 8px; align-items: center; padding: 8px 10px; background: #0b2545; color: #fff; z-index: 1001; }
    #ed-top a { color: #cfe3ff; text-decoration: none; font-size: 14px; white-space: nowrap; }
    #ed-top b { font-size: 15px; flex: 1; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #ed-top select { max-width: 38vw; padding: 6px; border-radius: 8px; border: 0; font-size: 13px; }
    #ed-rec-btn { border: 0; border-radius: 16px; padding: 6px 11px; font-size: 13px; font-weight: 700; background: #c62828; color: #fff; cursor: pointer; white-space: nowrap; }
    #ed-secure { display: none; background: #fff3cd; color: #6b4e00; font-size: 13px; padding: 7px 10px; z-index: 1001; }
    #ed-secure a { color: #0b4f9c; font-weight: 600; }
    #ed-map { flex: 1; min-height: 120px; }
    #ed-map.cross { cursor: crosshair; }
    #ed-map.cross .leaflet-interactive { cursor: crosshair; }
    #ed-map.hand .leaflet-interactive { cursor: pointer; }

    /* caja de herramientas */
    #tb { position: absolute; left: 10px; top: 62px; z-index: 1000; width: 214px; background: rgba(255,255,255,.97); border-radius: 14px;
        box-shadow: 0 3px 14px rgba(0,0,0,.25); padding: 8px; user-select: none; }
    #tb.min .tb-body { display: none; }
    .tb-head { display: flex; align-items: center; justify-content: space-between; font-size: 12px; font-weight: 700; color: #4b5563; margin-bottom: 6px; }
    .tb-head button { border: 0; background: none; font-size: 15px; cursor: pointer; padding: 0 4px; color: #4b5563; }
    .tb-modes { display: grid; grid-template-columns: repeat(5, 1fr); gap: 4px; margin-bottom: 8px; }
    .tb-mode { border: 1px solid #dde3ee; background: #fff; border-radius: 9px; padding: 5px 0 3px; font-size: 10px; cursor: pointer; text-align: center; line-height: 1.1; color: #374151; }
    .tb-mode i { display: block; font-style: normal; font-size: 17px; margin-bottom: 2px; }
    .tb-mode.on { background: #1e88e5; border-color: #1e88e5; color: #fff; }
    .tb-mode.del.on { background: #c62828; border-color: #c62828; }
    .tb-icons { display: grid; grid-template-columns: repeat(5, 1fr); gap: 5px; }
    .tb-ico { position: relative; width: 34px; height: 34px; border-radius: 50%; color: #fff; font-weight: 700; font-size: 10px; display: flex; align-items: center;
        justify-content: center; border: 2px solid #fff; box-shadow: 0 1px 3px rgba(0,0,0,.4); cursor: pointer; margin: auto; }
    .tb-ico.on { outline: 3px solid #1e88e5; outline-offset: 1px; }
    .tb-ico.fiber { border-radius: 9px; font-size: 15px; }
    .tb-hint { font-size: 12px; color: #374151; margin-top: 8px; line-height: 1.35; min-height: 32px; }
    .tb-num { display: flex; align-items: center; gap: 6px; margin-top: 6px; font-size: 12px; }
    .tb-num b { flex: 1; font-family: ui-monospace, monospace; }
    .tb-num button, .tb-gps { border: 1px solid #cfd6e3; background: #fff; border-radius: 8px; padding: 4px 8px; font-size: 12px; cursor: pointer; }
    .tb-gps { width: 100%; margin-top: 6px; padding: 7px; font-weight: 600; }

    /* hoja (formularios) */
    #sheet { position: absolute; right: 10px; top: 62px; z-index: 1002; width: 360px; max-height: calc(100% - 74px); overflow: auto; background: #fff;
        border-radius: 14px; box-shadow: 0 4px 22px rgba(0,0,0,.3); padding: 12px; display: none; }
    #sheet.open { display: block; }
    @media (max-width: 640px) {
        #tb { left: 6px; right: 6px; top: auto; bottom: calc(6px + env(safe-area-inset-bottom)); width: auto; }
        .tb-icons { grid-template-columns: repeat(7, 1fr); }
        #sheet { left: 0; right: 0; top: auto; bottom: 0; width: auto; max-height: 72vh; border-radius: 16px 16px 0 0;
            padding-bottom: calc(12px + env(safe-area-inset-bottom)); }
    }
    .ed-btn { display: inline-flex; align-items: center; justify-content: center; gap: 6px; border: 0; border-radius: 10px; padding: 10px 13px; font-size: 14px;
        font-weight: 600; background: #1e88e5; color: #fff; cursor: pointer; }
    .ed-btn.ghost { background: #eef1f6; color: #1d2433; }
    .ed-btn.red { background: #c62828; }
    .ed-btn.green { background: #2e7d32; }
    .ed-btn[disabled] { opacity: .5; }
    .ed-row { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin: 8px 0; }
    .ed-row > .ed-btn { flex: 1; }
    .ed-f { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
    .ed-f label { display: block; font-size: 12px; color: #6b7280; margin-bottom: 2px; }
    .ed-f input, .ed-f select, .ed-f textarea { width: 100%; padding: 8px; border: 1px solid #cfd6e3; border-radius: 8px; font-size: 14px; font-family: inherit; }
    .ed-f .full { grid-column: 1 / -1; }
    .ed-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    .ed-chip { border: 1px solid #cfd6e3; border-radius: 16px; padding: 5px 10px; font-size: 13px; background: #fff; cursor: pointer; }
    .ed-chip.on { background: #e53935; color: #fff; border-color: #e53935; }
    .ed-h { display: flex; align-items: center; gap: 8px; margin-bottom: 8px; }
    .ed-h b { font-size: 15px; flex: 1; }
    .ed-h .x { border: 0; background: none; font-size: 20px; cursor: pointer; color: #6b7280; }
    .ed-note { font-size: 12px; color: #6b7280; margin: 4px 0; }
    .ed-err { background: #fdecea; color: #b71c1c; padding: 8px 10px; border-radius: 8px; font-size: 13px; margin-bottom: 8px; }
    .ed-stat { font-size: 14px; font-weight: 600; margin: 6px 0; }
    .ed-ico { display: inline-flex; align-items: center; justify-content: center; width: 30px; height: 30px; border-radius: 50%; color: #fff;
        font-weight: 700; font-size: 10px; border: 2px solid #fff; box-shadow: 0 1px 3px rgba(0,0,0,.35); flex: none; }
    label.ed-sw { display: flex; gap: 8px; align-items: center; font-size: 13px; margin: 6px 0; }
    label.ed-sw input { width: 18px; height: 18px; }

    /* mapa */
    .ed-pin { width: 28px; height: 28px; border-radius: 50%; color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 700;
        font-size: 10px; border: 2px solid #fff; box-shadow: 0 1px 4px rgba(0,0,0,.45); }
    .ed-pin.pending { border: 2px dashed #fff; opacity: .85; }
    .ed-pole { width: 12px; height: 12px; border-radius: 50%; background: #757575; border: 2px solid #fff; box-shadow: 0 0 2px rgba(0,0,0,.6); }
    .sel .ed-pin, .sel .ed-pole { outline: 3px solid #ffeb3b; outline-offset: 1px; }
    .ed-vtx { width: 14px; height: 14px; border-radius: 50%; background: #fff; border: 3px solid #e53935; }
    .ed-vtx.snap { border-color: #2e7d32; background: #c8e6c9; }
    .ed-vtx.drag { width: 16px; height: 16px; border-color: #1e88e5; cursor: move; }
    .ed-me { width: 16px; height: 16px; border-radius: 50%; background: #1e88e5; border: 3px solid #fff; box-shadow: 0 0 0 2px rgba(30,136,229,.4); }
    .ed-lbl { background: rgba(255,255,255,.85); border: 0; box-shadow: none; font-size: 10px; font-weight: 700; padding: 0 3px; }
    .ed-pop b { font-size: 14px; }
    .ed-pop .ed-row { margin: 6px 0 0; }
    .ed-pop .ed-btn { padding: 6px 9px; font-size: 12px; }

    /* aviso */
    #toast { position: absolute; left: 50%; transform: translateX(-50%); top: 64px; z-index: 1003; background: #1d2433; color: #fff; padding: 9px 14px;
        border-radius: 10px; font-size: 13px; box-shadow: 0 3px 12px rgba(0,0,0,.3); display: none; max-width: 92vw; }
    #toast.err { background: #b71c1c; }
    #toast a, #toast button { color: #90caf9; background: none; border: 0; font: inherit; font-weight: 700; cursor: pointer; margin-left: 8px; text-decoration: underline; }

    /* modo grabar */
    #rec { position: absolute; left: 6px; right: 6px; bottom: calc(6px + env(safe-area-inset-bottom)); z-index: 1000; background: #fff; border-radius: 14px;
        box-shadow: 0 3px 16px rgba(0,0,0,.3); padding: 10px; display: none; max-width: 560px; margin: 0 auto; }
    #rec.open { display: block; }
    .rec-top { display: flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; flex-wrap: wrap; }
    .rec-dot { width: 11px; height: 11px; border-radius: 50%; background: #c62828; animation: blink 1s infinite; }
    .rec-dot.paused { animation: none; background: #9e9e9e; }
    @keyframes blink { 50% { opacity: .2; } }
    .rec-types { display: flex; gap: 6px; overflow-x: auto; padding: 8px 0 4px; }
    .rec-types .tb-ico { flex: none; margin: 0; }
    .rec-place { font-size: 17px; padding: 14px; }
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
        <button type="button" id="ed-rec-btn" title="Recorrer con el GPS y marcar elementos">⏺ Grabar</button>
    </div>
    <div id="ed-secure"></div>
    <div id="ed-map"></div>
</div>
<div id="tb"></div>
<div id="sheet"></div>
<div id="rec"></div>
<div id="toast"></div>
<script type="application/json" id="ed-config">@json($config + ['csrf' => csrf_token(), 'docs' => route('ftth.docs')])</script>
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script src="{{ asset('js/ftth-editor.js') }}?v={{ config('portalkn.version') }}"></script>
</body>
</html>
