@extends('layouts.app')
@section('title', 'Tablero en vivo')
@section('content')
@php($office = \App\Models\AttendanceSetting::current())
<link rel="stylesheet" href="{{ asset('vendor/leaflet/leaflet.css') }}?v=1.9.4">
<style>
    .board{display:grid;grid-template-columns:minmax(0,1fr) 380px;gap:14px;align-items:start}
    #board-map{height:calc(100% - 0px);min-height:560px;border-radius:12px;border:1px solid var(--line)}
    .board-list{max-height:640px;overflow:auto;padding:0}
    .board-list .item{padding:10px 12px;border-top:1px solid var(--line);cursor:pointer}
    .board-list .item:hover{background:var(--soft)}
    .board-stats{display:grid;grid-template-columns:repeat(5,1fr);gap:10px;margin-bottom:12px}
    .board-stats .card{margin:0;padding:10px;text-align:center}.board-stats b{display:block;font-size:24px}
    .dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-right:4px}
    .board.full{position:fixed;inset:0;z-index:80;background:#fff;padding:12px;grid-template-columns:minmax(0,1fr) 400px}
    .board.full #board-map{min-height:calc(100vh - 24px)}.board.full .board-list{max-height:calc(100vh - 24px)}
    .board-list .item.sel{background:#eef3ff;border-left:4px solid var(--blue)}
    .share-box{display:flex;gap:6px;flex-wrap:wrap;margin-top:6px}.share-box .btn{padding:4px 10px;font-size:13px}
    .sel-pin{font-size:30px;line-height:1;filter:drop-shadow(0 2px 2px rgba(0,0,0,.45))}
    .tech-pin{background:#173d91;color:#fff;border:2px solid #fff;border-radius:16px;padding:2px 7px;font-size:12px;font-weight:700;white-space:nowrap;box-shadow:0 1px 4px rgba(0,0,0,.4)}
    @media (max-width:900px){.board{grid-template-columns:1fr}.board-stats{grid-template-columns:repeat(3,1fr)}}
</style>
<div class="head">
    <div><h1>Tablero en vivo</h1><p class="muted">Órdenes en ejecución, con la posición real de los técnicos. Se actualiza cada 30 segundos · <span id="board-at">—</span></p></div>
    <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
        <label class="small" for="board-sort">Ordenar:</label>
        <select id="board-sort" aria-label="Ordenar las órdenes">
            <option value="estado">Por estado (vencidas primero)</option>
            <option value="antiguedad">Por antigüedad (más vieja primero)</option>
            <option value="cliente">Por nombre de cliente</option>
            <option value="tipo">Por tipo de soporte</option>
            <option value="tecnico">Por técnico</option>
            <option value="orden">Por número de orden</option>
        </select>
        <button class="btn ghost" type="button" id="board-full">⛶ Pantalla completa</button></div>
</div>
<div class="board-stats">
    <div class="card"><b id="c-execution">—</b><span class="small">En ejecución</span></div>
    <div class="card"><b id="c-en_route" style="color:#b7791f">—</b><span class="small">En camino</span></div>
    <div class="card"><b id="c-in_progress" style="color:var(--blue)">—</b><span class="small">Trabajando</span></div>
    <div class="card"><b id="c-overdue" style="color:var(--bad)">—</b><span class="small">🚩 Vencidas</span></div>
    <div class="card"><b id="c-unstarted" style="color:#b7791f">—</b><span class="small">⏰ Sin salir</span></div>
</div>
<div class="board" id="board">
    <div id="board-map" data-lat="{{ $office->latitude ?? 18.45 }}" data-lng="{{ $office->longitude ?? -69.64 }}"></div>
    <div class="card board-list"><div id="board-list"><p class="muted" style="padding:12px">Cargando…</p></div>
        <p class="muted small" style="padding:8px 12px;margin:0;border-top:1px solid var(--line)">
            <span class="dot" style="background:#9aa3b5"></span>Asignada <span class="dot" style="background:#d69e2e"></span>En camino
            <span class="dot" style="background:#173d91"></span>Trabajando <span class="dot" style="background:#e30613"></span>Vencida.
            Las órdenes sin coordenadas en DomISP salen solo en la lista.</p></div>
</div>
<script src="{{ asset('vendor/leaflet/leaflet.js') }}?v=1.9.4"></script>
<script src="{{ asset('js/order-board.js') }}?v={{ config('portalkn.version') }}" data-url="{{ route('orders.board.data') }}" defer></script>
@endsection
