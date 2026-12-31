@extends('layouts.app')
@section('title', 'KN Chat')
@section('content')
<link rel="stylesheet" href="{{ asset('css/kn-chat.css') }}?v={{ config('portalkn.version') }}">
<div class="knc" id="knc"
     data-inbox="{{ route('chat.inbox') }}" data-users="{{ route('chat.users') }}" data-direct="{{ route('chat.direct') }}" data-group="{{ route('chat.group') }}"
     data-base="{{ url('chat/api') }}" data-files="{{ url('chat/archivo') }}" data-open="{{ $open }}" data-me="{{ auth()->id() }}"
     data-manage="{{ $canManage ? 1 : 0 }}" data-all="{{ $seesAll ? 1 : 0 }}">
    <aside class="knc-list">
        <div class="knc-list-head">
            <b>💬 KN Chat</b>
            <span style="display:flex;gap:6px">
                <button class="btn ghost sm" type="button" data-new-direct title="Nueva conversación">＋ Directa</button>
                @if ($canManage)<button class="btn ghost sm" type="button" data-new-group title="Nuevo grupo">＋ Grupo</button>@endif
            </span>
        </div>
        <input type="search" class="knc-search" placeholder="Buscar conversación, orden o persona" data-search>
        <div class="knc-filters">
            <button type="button" class="on" data-filter="">Todas</button>
            <button type="button" data-filter="order">Órdenes</button>
            <button type="button" data-filter="group">Grupos</button>
            <button type="button" data-filter="direct">Directas</button>
            <button type="button" data-history title="Conversaciones de órdenes cerradas o canceladas">🗄 Historial</button>
            @if ($seesAll)<label class="small" title="Control central: todas las conversaciones del portal"><input type="checkbox" data-all-toggle> Ver todas</label>@endif
        </div>
        <div class="knc-items" data-items><p class="muted small" style="padding:12px">Cargando…</p></div>
    </aside>

    <section class="knc-thread" data-thread>
        <div class="knc-empty">
            <div style="font-size:42px">💬</div>
            <p><b>KN Chat</b></p>
            <p class="muted small">Elija una conversación. Cada orden tiene la suya, con su historia completa.</p>
        </div>
    </section>

    <aside class="knc-info" data-info hidden></aside>
</div>

{{-- Ventanas: nueva directa / nuevo grupo / agregar participante --}}
<dialog class="knc-dialog" data-dialog>
    <form method="dialog" data-dialog-form>
        <h2 data-dialog-title></h2>
        <div data-dialog-extra></div>
        <input type="search" placeholder="Buscar persona" data-dialog-search>
        <div class="knc-people" data-dialog-people></div>
        <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:12px">
            <button class="btn ghost" value="cancel" type="submit">Cancelar</button>
            <button class="btn" type="button" data-dialog-ok>Aceptar</button>
        </div>
    </form>
</dialog>
<script src="{{ asset('js/kn-chat.js') }}?v={{ config('portalkn.version') }}" defer></script>
@endsection
