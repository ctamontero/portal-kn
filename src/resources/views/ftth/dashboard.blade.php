<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>Dashboard FTTH · Portal KN</title>
<link rel="icon" href="{{ asset('favicon.ico') }}">
<link rel="icon" type="image/png" sizes="192x192" href="{{ asset('img/icon-192.png') }}">
<link rel="apple-touch-icon" href="{{ asset('img/apple-touch-icon.png') }}">
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<style>
    @font-face { font-family: Inter; src: url('{{ asset('fonts/inter-400.woff') }}') format('woff'); font-weight: 400; font-display: swap; }
    @font-face { font-family: Inter; src: url('{{ asset('fonts/inter-500.woff') }}') format('woff'); font-weight: 500; font-display: swap; }
    @font-face { font-family: Inter; src: url('{{ asset('fonts/inter-600.woff') }}') format('woff'); font-weight: 600; font-display: swap; }
    @font-face { font-family: Inter; src: url('{{ asset('fonts/inter-700.woff') }}') format('woff'); font-weight: 700; font-display: swap; }
    :root { --navy: #0b2a5b; --navy2: #0d3a7a; --blue: #1e6fd9; --ink: #13284b; --muted: #5b6b85; --line: #dbe3ef; --bg: #eef3fa; --card: #fff;
        --green: #2e9e4f; --cyan: #17b5d4; --orange: #f5a623; --purple: #7e57c2; }
    * { box-sizing: border-box; }
    html, body { margin: 0; height: 100%; }
    body { font-family: Inter, system-ui, Arial, sans-serif; color: var(--ink); background: var(--bg); font-size: 13px; }
    button, input, select { font-family: inherit; }
    svg.i { width: 1em; height: 1em; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; flex: none; }
    a { color: var(--blue); }

    /* ---------- barra lateral ---------- */
    #side { position: fixed; left: 0; top: 0; bottom: 0; width: 230px; background: linear-gradient(180deg, #0b2a5b 0%, #0a2550 55%, #071a3d 100%); color: #fff;
        display: flex; flex-direction: column; z-index: 1100; overflow: hidden; }
    .logo { padding: 12px 14px 10px 14px; text-decoration: none; display: block; }
    .logo svg { width: 100%; height: auto; display: block; }
    #nav { padding: 18px 9px 0; display: flex; flex-direction: column; gap: 3px; position: relative; z-index: 2; }
    #nav a { display: flex; align-items: center; gap: 14px; padding: 9px 12px; color: #fff; text-decoration: none; border-radius: 9px; font-size: 15.5px; font-weight: 500; }
    #nav a svg.i { font-size: 23px; stroke-width: 1.6; opacity: .95; }
    #nav a:hover { background: rgba(255,255,255,.08); }
    #nav a.on { background: var(--blue); box-shadow: 0 2px 10px rgba(30,111,217,.45); }
    #nav a.dis { opacity: .45; pointer-events: none; }
    .fiber { position: absolute; left: 0; bottom: 0; width: 230px; height: 230px; z-index: 1; pointer-events: none; }

    /* ---------- principal ---------- */
    #main { margin-left: 230px; min-height: 100%; display: flex; flex-direction: column; }
    #hd { display: flex; align-items: center; gap: 14px; padding: 8px 22px 6px 22px; background: var(--bg); }
    #hd h1 { margin: 0; font-size: 31px; font-weight: 800; letter-spacing: -.4px; flex: 1; color: #0c1f44; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    #hd .hico { font-size: 40px; color: var(--blue); }
    #burger { display: none; border: 0; background: none; font-size: 24px; color: var(--navy); cursor: pointer; }
    .bell { position: relative; font-size: 22px; color: #0c1f44; background: none; border: 0; cursor: pointer; padding: 6px 12px; border-right: 1px solid var(--line); }
    .bell .dot { position: absolute; top: 3px; right: 9px; min-width: 9px; height: 9px; border-radius: 9px; background: #17c3b2; border: 2px solid var(--bg); }
    .user { position: relative; display: flex; align-items: center; gap: 9px; font-weight: 600; font-size: 14px; cursor: pointer; padding: 4px 2px; user-select: none; }
    .user svg.i { font-size: 30px; stroke-width: 1.4; }
    .user .menu { display: none; position: absolute; right: 0; top: 42px; background: #fff; border-radius: 10px; box-shadow: 0 6px 24px rgba(10,30,70,.2); min-width: 190px; padding: 6px; z-index: 1200; }
    .user.open .menu { display: block; }
    .user .menu a, .user .menu button { display: block; width: 100%; text-align: left; padding: 9px 10px; border: 0; background: none; color: var(--ink); text-decoration: none; font-size: 13px; border-radius: 7px; cursor: pointer; }
    .user .menu a:hover, .user .menu button:hover { background: #eef3fa; }

    #filters { display: flex; flex-wrap: wrap; align-items: center; gap: 10px 20px; padding: 6px 22px 8px; border-top: 1px solid #dde5f1; }
    #filters label { font-weight: 700; font-size: 14px; display: flex; align-items: center; gap: 9px; color: #0c1f44; }
    #filters select { height: 34px; width: 172px; padding: 0 10px; border: 1px solid #cfd9e8; border-radius: 6px; background: #fff; font-size: 13.5px; color: var(--ink); }
    .search { flex: 1; min-width: 220px; display: flex; height: 36px; border: 1px solid #cfd9e8; border-radius: 6px; overflow: hidden; background: #fff; }
    .search span { display: flex; align-items: center; padding: 0 8px 0 11px; color: #6b7a93; font-size: 16px; }
    .search input { flex: 1; border: 0; outline: 0; font-size: 13.5px; }
    .search button { width: 38px; border: 0; background: var(--blue); color: #fff; font-size: 17px; cursor: pointer; display: flex; align-items: center; justify-content: center; }
    #crumb { display: flex; align-items: center; gap: 10px; padding: 2px 24px 10px; font-size: 13.5px; color: var(--navy2); }
    #crumb a { color: var(--navy2); text-decoration: none; display: flex; align-items: center; gap: 7px; }
    #crumb svg.i { font-size: 16px; }
    #crumb .sep { color: #7a89a3; }

    #kpis { display: grid; grid-template-columns: 1fr 1.08fr 1.12fr 0.95fr 0.97fr 1.06fr 0.92fr 1fr; gap: 12px; padding: 0 12px 0 14px; }
    .kpi { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(16,40,80,.12); display: flex; align-items: center; gap: 12px; padding: 12px 14px; min-height: 76px; cursor: pointer;
        border: 1px solid #e3eaf4; transition: box-shadow .15s; }
    .kpi:hover { box-shadow: 0 3px 12px rgba(16,40,80,.18); }
    .kpi.on { border-color: var(--blue); }
    .kpi svg.i { font-size: 42px; color: #1565c0; stroke-width: 1.5; }
    .kpi b { display: block; font-size: 25px; font-weight: 800; line-height: 1; color: #0c1f44; }
    .kpi span { display: block; font-size: 13.5px; font-weight: 500; color: #13284b; line-height: 1.15; margin-top: 3px; }

    .rows { display: flex; flex-direction: column; gap: 14px; padding: 14px 10px 16px 14px; flex: 1; }
    .row { display: grid; gap: 12px; align-items: stretch; }
    .row.r1 { grid-template-columns: minmax(0, 1fr) 375px; }
    .row.r2 { grid-template-columns: minmax(0, 1.55fr) minmax(0, 1fr); }
    .row.one { grid-template-columns: minmax(0, 1fr); }
    .panel { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(16,40,80,.13); overflow: hidden; display: flex; flex-direction: column; min-width: 0; border: 1px solid #e0e8f3; }
    .ph { background: linear-gradient(180deg, #0f3c7c, #0b2f66); color: #fff; display: flex; align-items: center; gap: 10px; padding: 0 14px; height: 38px; flex: none; }
    .ph svg.i { font-size: 21px; }
    .ph h2 { margin: 0; font-size: 17px; font-weight: 700; white-space: nowrap; }
    .ph small { font-size: 14px; font-weight: 500; opacity: .95; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .ph .sp { flex: 1; }
    .pbtn { display: inline-flex; align-items: center; gap: 6px; height: 26px; padding: 0 12px; border-radius: 4px; border: 1px solid rgba(255,255,255,.75); background: transparent; color: #fff;
        font-size: 13px; font-weight: 500; cursor: pointer; white-space: nowrap; }
    .pbtn.add { background: #1bb5d8; border-color: #1bb5d8; }
    .pbtn:hover { background: rgba(255,255,255,.14); }
    .pbtn.add:hover { background: #19a5c5; }
    .pbtn[disabled] { opacity: .45; cursor: default; }
    .legend { display: flex; gap: 18px; align-items: center; font-size: 13px; font-weight: 500; }
    .legend i { display: inline-block; width: 13px; height: 13px; border-radius: 50%; margin-right: 6px; vertical-align: -2px; }

    /* esquema */
    #scheme-wrap { position: relative; overflow: auto; flex: 1; min-height: 330px; max-height: 520px; }
    #scheme { position: relative; }
    #scheme svg.lines { position: absolute; left: 0; top: 0; pointer-events: none; }
    .nd { position: absolute; border-radius: 9px; display: flex; align-items: center; gap: 7px; padding: 4px 8px; cursor: pointer; font-weight: 700; color: #0c1f44;
        line-height: 1.12; border: 1.2px solid; box-shadow: 0 1px 2px rgba(16,40,80,.12); font-size: 12px; user-select: none; }
    .nd svg.i { font-size: 22px; stroke-width: 1.6; }
    .nd small { display: block; font-weight: 600; }
    .nd.sel { box-shadow: 0 0 0 2.5px #ff9800; }
    .nd.route { box-shadow: 0 0 0 3px #ff6d00, 0 0 12px rgba(255,109,0,.6); }
    .nd.dim { opacity: .35; }
    .nd .tg { position: absolute; right: -9px; top: 50%; transform: translateY(-50%); width: 17px; height: 17px; border-radius: 50%; background: #fff; border: 1px solid #9fb3cf;
        font-size: 11px; line-height: 15px; text-align: center; color: var(--navy2); font-weight: 800; cursor: pointer; z-index: 2; opacity: 0; transition: opacity .15s; }
    .nd:hover .tg, .nd .tg.on { opacity: 1; }
    .nd.nap span, .nd.odf div { white-space: nowrap; }
    .nd.of { background: #e7f1fd; border-color: #8db9ec; flex-direction: column; justify-content: center; text-align: center; font-size: 15px; gap: 4px; }
    .nd.of svg.i { font-size: 40px; color: #1565c0; stroke-width: 1.5; }
    .nd.of small { font-size: 12.5px; font-weight: 500; color: var(--navy2); }
    .rk { position: absolute; background: #fff; border: 2px solid #1e6fd9; border-radius: 10px; padding: 8px 9px 9px; box-shadow: 0 1px 3px rgba(16,40,80,.12); }
    .rk .rh { display: flex; align-items: center; gap: 10px; font-weight: 800; font-size: 16px; padding: 2px 2px 8px; cursor: pointer; }
    .rk .rh svg.i { font-size: 30px; color: #0c1f44; stroke-width: 1.6; }
    .rk .eq { display: flex; align-items: center; gap: 12px; background: #eef1f6; border-radius: 6px; padding: 0 10px; height: 27px; margin-top: 6.5px; font-weight: 700; font-size: 13px; cursor: pointer;
        white-space: nowrap; overflow: hidden; }
    .rk .eq svg.i { font-size: 20px; stroke-width: 1.6; }
    .rk .eq.sel { box-shadow: 0 0 0 2px #ff9800; }
    .rk .eq.route { box-shadow: 0 0 0 2.5px #ff6d00; }
    .rk .none { color: var(--muted); font-size: 12px; font-weight: 500; padding: 6px 4px; }
    .nd.odf { background: #dcf2fb; border-color: #95cfe8; font-size: 13.5px; }
    .nd.odf svg.i { font-size: 27px; }
    .nd.ce { background: #efe8fb; border-color: #cdbaf0; font-size: 11.5px; font-weight: 600; }
    .nd.ce svg.i { color: var(--purple); }
    .nd.cd { background: #e4effb; border-color: #aecbee; font-size: 11.5px; font-weight: 600; }
    .nd.cd svg.i { color: #1565c0; }
    .nd.nap { background: #e3f5e8; border-color: #9fd8b0; border-radius: 7px; font-size: 12.5px; }
    .nd.nap svg.i { color: var(--green); font-size: 19px; stroke-width: 2.2; }
    .nd.cli { background: #eef2f8; border-color: #cbd6e6; border-radius: 7px; font-size: 11px; font-weight: 600; }
    .nd.cli svg.i { color: #1565c0; font-size: 24px; }
    .nd.loose { background: #f6f7f9; border-style: dashed; border-color: #a9b4c4; font-size: 12px; font-weight: 600; }
    .empty { padding: 30px; text-align: center; color: var(--muted); }

    /* detalle */
    #detail { padding: 8px 10px 10px; overflow: auto; flex: 1; }
    #detail table { width: 100%; border-collapse: collapse; font-size: 13px; }
    #detail th { text-align: left; font-weight: 700; padding: 6.5px 8px; width: 132px; color: #0c1f44; vertical-align: top; border-bottom: 1px solid #edf1f7; }
    #detail td { padding: 6.5px 8px; color: #13284b; border-bottom: 1px solid #edf1f7; vertical-align: top; }
    #detail tr:nth-child(odd) th, #detail tr:nth-child(odd) td { background: #f7f9fc; }
    #detail .pin { color: var(--blue); cursor: pointer; font-size: 15px; vertical-align: -2px; margin-left: 6px; }
    #detail .acts { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 10px; }
    .btn { display: inline-flex; align-items: center; gap: 6px; border: 1px solid #cdd8e8; background: #fff; color: var(--ink); border-radius: 6px; padding: 7px 11px; font-size: 12.5px;
        font-weight: 600; cursor: pointer; text-decoration: none; }
    .btn.pri { background: var(--blue); border-color: var(--blue); color: #fff; }
    .pill { display: inline-flex; align-items: center; gap: 6px; padding: 2px 10px 2px 7px; border-radius: 4px; font-size: 12.5px; font-weight: 600; white-space: nowrap; }
    .pill i { width: 9px; height: 9px; border-radius: 50%; display: inline-block; }
    .pill.activo { background: #e5f5ea; color: #1d7a3c; } .pill.activo i { background: #2e9e4f; }
    .pill.uso { background: #e6f0fd; color: #1557b0; } .pill.uso i { background: #1e6fd9; }
    .pill.disponible { background: #e2f6fa; color: #0f7f97; } .pill.disponible i { background: #17b5d4; }
    .pill.pendiente { background: #fff3de; color: #a76600; } .pill.pendiente i { background: #f5a623; }
    .pill.retirado { background: #eceff3; color: #5b6b85; } .pill.retirado i { background: #9aa5b5; }
    #detail .pill.big { background: #2e9e4f; color: #fff; } #detail .pill.big i { background: #fff; }
    #detail .pill.big.uso { background: #1e6fd9; } #detail .pill.big.disponible { background: #17b5d4; } #detail .pill.big.pendiente { background: #f5a623; } #detail .pill.big.retirado { background: #8a96a8; }

    /* inventario */
    #inv-wrap { overflow: auto; flex: 1; }
    #inv { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    #inv th { position: sticky; top: 0; background: #f3f6fa; text-align: left; padding: 9px 9px; font-weight: 700; font-size: 13px; color: #0c1f44; border-bottom: 1px solid var(--line);
        cursor: pointer; white-space: nowrap; }
    #inv th.s::after { content: ' ▲'; font-size: 9px; color: var(--blue); }
    #inv th.s.d::after { content: ' ▼'; }
    #inv td { padding: 8px 9px; border-bottom: 1px solid #edf1f7; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 210px; }
    #inv tr { cursor: pointer; }
    #inv tbody tr:hover td { background: #f5f9ff; }
    #inv tr.sel td { background: #fff7e6; }
    #inv td.t { display: flex; align-items: center; gap: 8px; }
    #inv td.t svg.i { font-size: 19px; color: #0c1f44; stroke-width: 1.7; }
    .pager { display: flex; align-items: center; gap: 6px; padding: 7px 10px; border-top: 1px solid #edf1f7; font-size: 12px; color: var(--muted); flex: none; }
    .pager .sp { flex: 1; }
    .pager button { border: 1px solid #cdd8e8; background: #fff; border-radius: 5px; min-width: 28px; height: 26px; cursor: pointer; font-size: 12px; }
    .pager button.on { background: var(--blue); color: #fff; border-color: var(--blue); }

    /* cobertura */
    .cov { display: flex; flex: 1; min-height: 280px; gap: 0; }
    #covmap { flex: 1; min-width: 0; min-height: 280px; background: #eef1f4; }
    /* 2.53 · edición en el mapa y pantalla completa */
    .edtools { display: flex; flex-direction: column; background: #fff; }
    .edtools button { border: 0; border-bottom: 1px solid #ccc; background: #fff; padding: 6px 9px; font: 600 12px Inter, Arial, sans-serif; cursor: pointer; text-align: left; color: #0c1f44; }
    .edtools button:last-child { border-bottom: 0; text-align: center; font-size: 16px; }
    .edtools button.on { background: #1e6fd9; color: #fff; }
    #covmap.mode-move .leaflet-interactive, #covmap.mode-move .leaflet-marker-icon { cursor: move; }
    #covmap.mode-connect, #covmap.mode-connect .leaflet-interactive, #covmap.mode-connect .leaflet-marker-icon { cursor: crosshair; }
    #p-map:fullscreen, #p-map.fs { background: #fff; padding: 10px; overflow: auto; }
    #p-map.fs { position: fixed; inset: 0; z-index: 3000; }
    #p-map:fullscreen #covmap, #p-map.fs #covmap { min-height: calc(100vh - 70px) !important; }
    html.fs #main, html:fullscreen { overflow: auto; }
    .refs { width: 148px; flex: none; padding: 10px 10px; border-left: 1px solid #edf1f7; background: #fbfcfe; overflow: auto; }
    .refs h3 { margin: 0 0 8px; font-size: 13.5px; }
    .refs div { display: flex; align-items: center; gap: 8px; font-size: 11.5px; font-weight: 500; margin: 0 0 11px; line-height: 1.15; }
    .refs .sw { width: 17px; height: 17px; border-radius: 3px; border: 1.5px solid; flex: none; }
    .refs .dt { width: 12px; height: 12px; border-radius: 50%; flex: none; margin: 0 2.5px; }
    .refs svg.i { font-size: 18px; flex: none; }
    .zlbl { background: none; border: 0; box-shadow: none; text-align: center; font-weight: 800; color: #0c1f44; font-size: 14px; line-height: 1.15; white-space: nowrap; text-shadow: 0 0 3px #fff, 0 0 3px #fff; }
    .zlbl small { display: block; font-size: 13px; font-weight: 700; }
    .zlbl svg.i { font-size: 15px; vertical-align: -2px; stroke-width: 2.2; }
    .noc { background: #fff; border: 1.5px solid #9fb3cf; border-radius: 4px; padding: 3px 6px; text-align: center; font-weight: 700; font-size: 11px; color: #0c1f44; white-space: nowrap; box-shadow: 0 1px 4px rgba(0,0,0,.2); }
    .noc svg.i { font-size: 26px; display: block; margin: 0 auto 2px; color: #0c1f44; stroke-width: 1.6; }
    .mk-nap { color: var(--green); font-size: 16px; filter: drop-shadow(0 0 1px #fff) drop-shadow(0 0 1px #fff); }
    .mk-sel { width: 22px; height: 22px; border-radius: 50%; border: 3px solid #ff6d00; box-shadow: 0 0 0 4px rgba(255,109,0,.3); animation: pulse 1.3s infinite; }
    @keyframes pulse { 50% { box-shadow: 0 0 0 10px rgba(255,109,0,0); } }

    /* secciones */
    #frame { flex: 1; border: 0; width: 100%; min-height: 560px; display: block; }
    .cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 12px; padding: 14px; }
    .card { border: 1px solid #e0e8f3; border-radius: 8px; padding: 12px 14px; background: #fff; }
    .card h3 { margin: 0 0 4px; font-size: 15px; }
    .card p { margin: 3px 0; color: var(--muted); font-size: 12.5px; }
    .card .acts { display: flex; gap: 6px; flex-wrap: wrap; margin-top: 10px; }
    .metric { display: flex; flex-direction: column; gap: 4px; }
    .metric b { font-size: 24px; font-weight: 800; }
    .bar { height: 10px; border-radius: 6px; background: #e8edf5; overflow: hidden; display: flex; margin-top: 6px; }
    .bar i { display: block; height: 100%; }

    /* ventana (editar) */
    #modal { position: fixed; inset: 0; background: rgba(8,20,45,.45); z-index: 1500; display: none; align-items: center; justify-content: center; padding: 14px; }
    #modal.open { display: flex; }
    #modal .box { background: #fff; border-radius: 10px; width: 560px; max-width: 100%; max-height: calc(100% - 24px); overflow: auto; box-shadow: 0 12px 40px rgba(0,0,0,.35); }
    #modal .box .ph { position: sticky; top: 0; z-index: 1; }
    #modal .body { padding: 14px; }
    .f { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .f label { display: block; font-size: 12px; color: var(--muted); margin-bottom: 3px; font-weight: 600; }
    .f input, .f select, .f textarea { width: 100%; padding: 8px; border: 1px solid #cdd8e8; border-radius: 6px; font-size: 13.5px; font-family: inherit; }
    .f .full { grid-column: 1 / -1; }
    .err { background: #fdecea; color: #b71c1c; padding: 8px 10px; border-radius: 6px; margin-bottom: 10px; }
    #expmenu { position: fixed; z-index: 1400; background: #fff; border-radius: 9px; box-shadow: 0 8px 26px rgba(10,30,70,.28); padding: 6px; display: none; min-width: 210px; }
    #expmenu.open { display: block; }
    #expmenu button { display: flex; width: 100%; gap: 10px; align-items: baseline; border: 0; background: none; padding: 9px 10px; border-radius: 6px; cursor: pointer; font-size: 13.5px; font-weight: 700; color: var(--ink); text-align: left; }
    #expmenu button small { font-weight: 400; color: var(--muted); font-size: 11.5px; }
    #expmenu button:hover { background: #eef3fa; }
    #toast { position: fixed; left: 50%; bottom: 22px; transform: translateX(-50%); background: #13284b; color: #fff; padding: 10px 16px; border-radius: 8px; z-index: 1600; display: none; font-size: 13px; }
    #toast.err { background: #b71c1c; }
    #loading { padding: 40px; text-align: center; color: var(--muted); }

    @media (max-width: 1500px) { #kpis { grid-template-columns: repeat(4, 1fr); } #filters select { width: 150px; } }
    @media (max-width: 1250px) {
        .row.r1, .row.r2 { grid-template-columns: minmax(0, 1fr); }
        #hd h1 { font-size: 24px; }
    }
    @media (max-width: 900px) {
        #side { transform: translateX(-100%); transition: transform .2s; box-shadow: 4px 0 20px rgba(0,0,0,.3); }
        body.nav-open #side { transform: none; }
        #main { margin-left: 0; }
        #burger { display: block; }
        #hd { padding: 8px 12px; gap: 8px; }
        #hd .hico { display: none; }
        #hd h1 { font-size: 19px; }
        .user span.nm { display: none; }
        #filters { padding: 6px 12px; gap: 8px 12px; }
        #filters label { font-size: 12.5px; }
        #filters select { min-width: 0; width: 150px; }
        #kpis { grid-template-columns: repeat(2, 1fr); padding: 0 10px; }
        .kpi { min-height: 64px; padding: 10px; }
        .kpi svg.i { font-size: 32px; }
        .rows { padding: 12px 8px; }
        .ph small { display: none; }
        .legend { gap: 8px; font-size: 11px; }
        .refs { display: none; }
        .ph { flex-wrap: wrap; height: auto; min-height: 38px; padding: 6px 10px; row-gap: 6px; }
        .ph .sp { flex-basis: 100%; height: 0; }
        #filters { display: grid; grid-template-columns: 1fr 1fr; }
        #filters label { flex-direction: column; align-items: stretch; gap: 3px; font-size: 11.5px; }
        #filters select { width: 100%; }
        .search { grid-column: 1 / -1; }
        #hd h1 .long { display: none; }
        #hd h1 span.short { display: inline; }
    }
    #hd h1 .short { display: none; }
</style>
</head>
<body>
<aside id="side">
    <a class="logo" href="#resumen" aria-label="Kamsys Network">
        <svg viewBox="0 0 220 86" xmlns="http://www.w3.org/2000/svg" role="img">
            <defs>
                <linearGradient id="lg1" x1="0" y1="1" x2="1" y2="0"><stop offset="0" stop-color="#0d7ae6"/><stop offset="1" stop-color="#4fd3ff"/></linearGradient>
                <linearGradient id="lg2" x1="0" y1="1" x2="1" y2="0"><stop offset="0" stop-color="#1565c0"/><stop offset="1" stop-color="#29b6f6"/></linearGradient>
            </defs>
            <path d="M8 60 C 4 30, 26 6, 62 8 C 40 14, 22 32, 22 60 Z" fill="url(#lg1)"/>
            <path d="M28 60 C 27 40, 40 24, 64 21 C 50 30, 42 42, 41 60 Z" fill="url(#lg2)" opacity=".9"/>
            <text x="66" y="33" fill="#fff" font-family="Inter, Arial, sans-serif" font-weight="800" font-size="29" letter-spacing="-.3">Kamsys</text>
            <text x="66" y="62" fill="#3cc6ff" font-family="Inter, Arial, sans-serif" font-weight="800" font-size="29" letter-spacing="-.3">Network</text>
            <text x="110" y="81" fill="#fff" font-family="Inter, Arial, sans-serif" font-weight="500" font-size="11" text-anchor="middle">Una marca de Soluciones Liven</text>
        </svg>
    </a>
    <nav id="nav"></nav>
    <svg class="fiber" id="fiber" viewBox="0 0 230 230" preserveAspectRatio="xMinYMax slice"></svg>
</aside>
<div id="main">
    <header id="hd">
        <button id="burger" aria-label="Menú">☰</button>
        <span class="hico" id="hico"></span>
        <h1><span class="long">Dashboard de Documentación de la Red</span><span class="short">Dashboard FTTH</span></h1>
        <button class="bell" id="fullbtn" data-full title="Pantalla completa">⛶</button>
        <button class="bell" id="bell" title="Pendientes"></button>
        <div class="user" id="user"></div>
    </header>
    <div id="filters"></div>
    <div id="crumb"></div>
    <div id="kpis"></div>
    <div class="rows" id="rows"><div id="loading">Cargando la red…</div></div>
</div>
<div id="modal"><div class="box" id="modal-box"></div></div>
<div id="expmenu"></div>
<div id="toast"></div>
<form id="logout" method="POST" action="{{ $config['urls']['logout'] }}" style="display:none">@csrf</form>
<script type="application/json" id="db-config">@json($config)</script>
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script src="{{ asset('js/ftth-export.js') }}?v={{ config('portalkn.version') }}"></script>
<script src="{{ asset('js/ftth-symbols.js') }}?v={{ config('portalkn.version') }}"></script>
<script src="{{ asset('js/ftth-dashboard.js') }}?v={{ config('portalkn.version') }}"></script>
</body>
</html>
