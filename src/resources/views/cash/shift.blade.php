@extends('layouts.app')
@section('title', 'Abrir turno')
@section('content')
@php($me = auth()->user())
@php($money = fn ($v) => $v === null ? '' : number_format((float) $v, 2))
<style>
    .locked { opacity: .55; }
    .locked-note { background: #fff8e1; border: 1px solid #ffe08a; color: #6b4e00; border-radius: 10px; padding: 10px 14px; margin-bottom: 12px; }
    #apertura fieldset { border: 0; padding: 0; margin: 0; min-width: 0; }
    .cash-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; }
    .cash-grid input { font-size: 18px; font-weight: 700; text-align: right; }
    .shift-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
    .shift-actions .btn { padding: 12px 18px; font-size: 15px; }
    tr.row-absent td { background: #fdf3f3; }
    tr.row-present td { background: #f1faf3; }
    @media (max-width: 700px) { .cash-grid { grid-template-columns: 1fr; } }
</style>
<div class="head">
    <div>
        <h1>Abrir turno</h1>
        <p class="muted">{{ $date->translatedFormat('l d \d\e F \d\e Y') }}. Presione «Abrir turno», ponche su entrada, pase lista (presente con su hora, o ausente),
            anote el efectivo de apertura y confirme. Confirmada, ya no se modifica.</p>
    </div>
    <form method="get" style="display:flex;gap:6px"><input type="date" name="fecha" value="{{ $date->toDateString() }}" max="{{ today()->toDateString() }}"><button class="btn ghost sm" type="submit">Ver día</button></form>
</div>

{{-- 1 · el turno --}}
<div class="card">
    @if (! $shift && $isToday)
        <div class="shift-actions">
            <form method="post" action="{{ route('cash.shift.open') }}">@csrf<button class="btn" type="submit" style="font-size:17px;padding:13px 26px">▶ Abrir turno</button></form>
            <span class="muted">El turno de hoy no se ha abierto. Todo queda deshabilitado hasta que lo abra.</span>
        </div>
    @elseif (! $shift)
        <p class="muted" style="margin:0">Ese día no se abrió turno en el portal.</p>
    @else
        <p style="margin:0">Abierto por <b>{{ \App\Models\DailyClosing::fullName($shift->opener) }}</b> a las <b>{{ $shift->opened_at->format('h:i A') }}</b>.
            @if ($shift->confirmed_at && ! $shift->reopened_at)
                <span class="badge ok">Confirmado</span> por {{ \App\Models\DailyClosing::fullName($shift->confirmer) }} el {{ $shift->confirmed_at->format('d/m/Y h:i A') }}.
            @elseif ($shift->reopened_at)
                <span class="badge warn">Reabierto</span> por {{ \App\Models\DailyClosing::fullName($shift->reopener) }} el {{ $shift->reopened_at->format('d/m/Y h:i A') }}.
            @else
                <span class="badge warn">Sin confirmar</span>
            @endif
        </p>
        @if ($shift->clock_pulled_at)<p class="small muted" style="margin:6px 0 0">Último halado del ponchador: {{ $shift->clock_pulled_at->format('h:i A') }} · {{ $shift->clock_result }}</p>@endif
        @if ($shift->canReopen($me))
            <form method="post" action="{{ route('cash.shift.reopen', $shift) }}" style="margin-top:10px" onsubmit="return confirm('¿Reabrir la apertura del {{ $shift->shift_date->format('d/m/Y') }}? Quedará en el registro de auditoría.')">@csrf
                <button class="btn ghost sm" type="submit">🔓 Reabrir turno (superusuario)</button></form>
        @endif
        {{-- 2.33 · brigadas del día (se arman aparte; no dependen de la confirmación) --}}
        @if ($isToday && $me->hasPermission('orders.manage'))
            @php($todayBrigades = app(\App\Domain\Orders\Brigades::class)->forDate(today()))
            <p style="margin:10px 0 0"><a class="btn ghost sm" href="{{ route('orders.brigades') }}">👥 Brigadas del día ({{ $todayBrigades->count() }})</a>
                @if ($todayBrigades->isEmpty())<span class="muted small">Arme quién sale con quién hoy para asignar las órdenes a las brigadas.</span>@endif</p>
        @endif
    @endif
</div>

@if ($shift && ! $editable && ! $shift->confirmed_at && ! $isToday)
    <div class="locked-note">Esta apertura no se confirmó ese día. Solo un superusuario puede reabrirla.</div>
@endif

{{-- 2 · ponchador --}}
@if ($isToday)
<div class="card @if (! $editable) locked @endif">
    <h2>Ponches del ponchador</h2>
    <fieldset @disabled(! $editable) style="border:0;padding:0;margin:0">
        @if ($settings->hasClock())
            <form method="post" action="{{ route('cash.shift.pull') }}" style="margin-bottom:10px" data-keep>
                @csrf
                <button class="btn" type="submit">⬇ Importar ponches del ponchador</button>
                <span class="muted small">{{ $settings->clock_ip }}:{{ $settings->clock_port }} ({{ strtoupper($settings->clock_protocol ?: 'udp') }})</span>
            </form>
        @else
            <p class="small muted">Para importar directo del ponchador, configure su IP en Administración → Configuraciones → Ponchador. Mientras tanto, suba el archivo exportado.</p>
        @endif
        <form method="post" action="{{ route('cash.shift.import') }}" enctype="multipart/form-data" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center" data-keep>
            @csrf
            <input type="file" name="file" accept=".txt,.csv,.dat,.log" required>
            <button class="btn ghost sm" type="submit">Subir archivo (attlog / CSV)</button>
        </form>
    </fieldset>
    @if ($imports->isNotEmpty())
        <p class="small muted" style="margin-top:8px">Últimas cargas: @foreach ($imports as $i){{ $i->created_at->format('d/m h:i A') }} ({{ $i->imported }} nuevas)@if (! $loop->last) · @endif @endforeach</p>
    @endif
</div>
@endif

{{-- ponche propio (formulario aparte) --}}
<form method="post" action="{{ route('cash.shift.punch') }}" id="ponchar-form" data-keep>@csrf
    <input type="hidden" name="gps_lat"><input type="hidden" name="gps_lng"><input type="hidden" name="gps_acc">
</form>
@if ($shift)
    <form method="post" action="{{ route('cash.shift.cancel', $shift) }}" id="cancelar-form">@csrf</form>
@endif

{{-- 3 · pase de lista y efectivo de apertura --}}
<form method="post" action="{{ $shift ? route('cash.shift.confirm', $shift) : '#' }}" id="apertura" data-shift="{{ $shift?->id }}" @class(['locked' => ! $editable && ! ($shift && $shift->confirmed_at)])>
    @csrf
    <fieldset @disabled(! $editable)>
    <div class="card" style="padding:0">
        <h2 style="padding:12px 14px 0">Asistencia del personal</h2>
        <table>
            <tr><th>Empleado</th><th>Ponche de hoy</th><th style="width:230px">Asistencia</th><th style="width:130px">Hora de entrada</th><th>Aviso</th></tr>
            @forelse ($employees as $e)
                @php($p = $punches[$e->id] ?? null)
                @php($r = $roll[$e->id] ?? null)
                @php($w = $warnings[$e->id] ?? null)
                @php($own = $shift && \App\Domain\Attendance\ShiftOpenings::isOwnRow($me, $shift, $e->id))
                @php($st = old('rows.'.$e->id.'.status', $r?->status ?? ''))
                <tr data-row="{{ $e->id }}" @class(['row-present' => $st === 'present' || ($own && $p), 'row-absent' => $st === 'absent'])>
                    <td>{{ $e->fullName() }} @if ($own)<span class="badge">Usted</span>@endif <span class="muted small">{{ $e->position_title }}</span></td>
                    <td class="small">
                        @if ($p)
                            <b>{{ $p->marked_at->format('h:i A') }}</b> · {{ $p->sourceLabel() }}
                            @if ($p->source === 'reloj') <span class="muted">(ponchador)</span>
                            @elseif ($p->mapsUrl()) · <a href="{{ $p->mapsUrl() }}" target="_blank" rel="noopener">📍</a>@if ($p->distance_m !== null) <span class="muted">a {{ $p->distance_m }} m</span>@endif
                            @elseif ($p->note) <span class="muted">({{ $p->note }})</span>
                            @endif
                        @else
                            <span class="muted">—</span>
                        @endif
                    </td>
                    @if (! $editable)
                        <td>
                            @if ($r)
                                @if ($r->isPresent())<span class="badge ok">Presente</span>@else<span class="badge bad">Ausente</span>@endif
                                <div class="small muted">{{ \App\Models\DailyClosing::fullName($r->recorder) }}, {{ $r->recorded_at->format('h:i A') }}</div>
                            @else<span class="muted small">—</span>@endif
                        </td>
                        <td>{{ $r?->entry_at?->format('h:i A') ?? '—' }}</td>
                    @elseif ($own)
                        <td>
                            @if ($p)<span class="badge ok">Presente</span> <span class="small muted">con su ponche</span>
                            @else<button type="submit" form="ponchar-form" class="btn" id="btn-ponchar">⏱ Ponchar</button>@endif
                        </td>
                        <td><input type="time" value="{{ $p?->marked_at->format('H:i') }}" readonly tabindex="-1" style="background:#f4f6fa"></td>
                    @else
                        <td>
                            <label class="small" style="margin-right:10px"><input type="radio" name="rows[{{ $e->id }}][status]" value="present" @checked($st === 'present') data-st="present"> Presente</label>
                            <label class="small"><input type="radio" name="rows[{{ $e->id }}][status]" value="absent" @checked($st === 'absent') data-st="absent"> Ausente</label>
                        </td>
                        <td><input type="time" name="rows[{{ $e->id }}][time]" data-time="{{ $e->id }}" @disabled($st === 'absent')
                            value="{{ old('rows.'.$e->id.'.time', $r?->entry_at?->format('H:i') ?? $p?->marked_at->format('H:i')) }}"></td>
                    @endif
                    <td class="small">
                        @if ($w)
                            <span title="{{ \App\Models\LatePunchWarning::MESSAGE }}">🚩</span> <b>{{ $w->punched_at->format('h:i A') }}</b> · {{ $w->reasonText() }}
                            <div class="muted">{{ $w->place }}@if ($w->mapsUrl()) · <a href="{{ $w->mapsUrl() }}" target="_blank" rel="noopener">mapa</a>@endif · {{ $w->acknowledged_at ? 'Leído '.$w->acknowledged_at->format('h:i A') : 'Sin leer' }}</div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">No hay personal en el pase de lista. Revise Administración → Configuraciones → Apertura de turno.</td></tr>
            @endforelse
        </table>
    </div>

    <div class="card">
        <h2>Efectivo de apertura</h2>
        <div class="cash-grid">
            <div><label for="petty">Efectivo en caja chica (monto de apertura)</label>
                <input id="petty" name="petty_cash_open" inputmode="decimal" autocomplete="off" placeholder="0.00"
                       value="{{ old('petty_cash_open', $shift?->petty_cash_open !== null ? $money($shift->petty_cash_open) : $money($settings->shift_petty_default)) }}"></div>
            <div><label for="general">Efectivo en caja general (monto de apertura)</label>
                <input id="general" name="general_cash_open" inputmode="decimal" autocomplete="off" placeholder="0.00"
                       value="{{ old('general_cash_open', $shift?->general_cash_open !== null ? $money($shift->general_cash_open) : $money($settings->shift_general_default)) }}"></div>
        </div>
    </div>
    </fieldset>

    @if ($editable)
        <div class="card shift-actions">
            <button class="btn" type="submit" id="btn-confirmar">✔ Confirmar apertura de turno</button>
            <button class="btn ghost" type="submit" form="cancelar-form" id="btn-cancelar">Cancelar y salir</button>
            <span class="muted small">Al confirmar se guarda todo y ya no se puede modificar.@if (! $me->hasPermission('attendance.approve')) Las entradas sin ponche quedan por aprobar.@endif</span>
        </div>
    @endif
</form>

<script>
(function () {
    'use strict';
    var form = document.getElementById('apertura');
    var editable = {{ $editable ? 'true' : 'false' }};
    var key = 'kn-shift-' + (form.getAttribute('data-shift') || '0');
    @if (session('shift_saved'))
        try { localStorage.removeItem('kn-shift-{{ session('shift_saved') }}'); } catch (e) {}
    @endif
    if (!editable) { return; }
    var rows = Array.prototype.slice.call(form.querySelectorAll('tr[data-row]'));
    var petty = document.getElementById('petty'), general = document.getElementById('general');

    function rowOf(el) { return el.closest('tr[data-row]'); }
    function timeOf(tr) { return tr.querySelector('input[data-time]'); }
    function status(tr) { var c = tr.querySelector('input[data-st]:checked'); return c ? c.value : ''; }
    function paint(tr) { var s = status(tr); tr.classList.toggle('row-present', s === 'present'); tr.classList.toggle('row-absent', s === 'absent'); }
    // siguiente fila sin marcar; si ya están todas, el efectivo en caja chica
    function next(from) {
        var i = rows.indexOf(from);
        for (var k = i + 1; k < rows.length; k++) {
            var r = rows[k].querySelector('input[data-st]');
            if (r && !status(rows[k])) { r.focus(); return; }
        }
        for (var j = 0; j < rows.length; j++) {
            var q = rows[j].querySelector('input[data-st]');
            if (q && !status(rows[j])) { q.focus(); return; }
        }
        petty.focus(); petty.select();
    }
    function save() {
        var d = { rows: {}, petty: petty.value, general: general.value };
        rows.forEach(function (tr) { var t = timeOf(tr); d.rows[tr.getAttribute('data-row')] = { s: status(tr), t: t ? t.value : '' }; });
        try { localStorage.setItem(key, JSON.stringify(d)); } catch (e) {}
    }
    // al volver de importar el ponchador o de ponchar, se recupera lo que ya había anotado
    @if (! session()->hasOldInput())
    try {
        var saved = JSON.parse(localStorage.getItem(key) || 'null');
        if (saved) {
            rows.forEach(function (tr) {
                var v = saved.rows[tr.getAttribute('data-row')];
                if (!v) { return; }
                var radio = v.s && tr.querySelector('input[data-st="' + v.s + '"]');
                if (radio) { radio.checked = true; }
                var t = timeOf(tr);
                if (t && v.t) { t.value = v.t; }
                if (t) { t.disabled = v.s === 'absent'; }
                paint(tr);
            });
            if (saved.petty) { petty.value = saved.petty; }
            if (saved.general) { general.value = saved.general; }
        }
    } catch (e) {}
    @endif

    form.querySelectorAll('input[data-st]').forEach(function (r) {
        r.addEventListener('change', function () {
            var tr = rowOf(r), t = timeOf(tr);
            paint(tr);
            if (r.value === 'absent') { if (t) { t.value = ''; t.disabled = true; } next(tr); }
            else if (t) { t.disabled = false; t.focus(); }
            save();
        });
    });
    form.querySelectorAll('input[data-time]').forEach(function (t) {
        t.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); if (t.value) { next(rowOf(t)); } } });
        t.addEventListener('change', save);
        t.addEventListener('blur', function () { if (t.value && t.value.length === 5) { save(); } });
    });
    petty.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); general.focus(); general.select(); } });
    general.addEventListener('keydown', function (ev) { if (ev.key === 'Enter') { ev.preventDefault(); document.getElementById('btn-confirmar').focus(); } });
    [petty, general].forEach(function (i) { i.addEventListener('input', save); });
    // Enter en cualquier otro campo no envía el formulario
    form.addEventListener('keydown', function (ev) { if (ev.key === 'Enter' && ev.target.tagName === 'INPUT' && ev.target.type === 'radio') { ev.preventDefault(); } });

    form.addEventListener('submit', function (ev) {
        if (!confirm('¿Confirmar la apertura de turno? Se guarda la asistencia y el efectivo de apertura, y ya no se podrá modificar.')) { ev.preventDefault(); return; }
        save();
    });
    var cancel = document.getElementById('cancelar-form');
    if (cancel) {
        cancel.addEventListener('submit', function (ev) {
            if (!confirm('¿Salir sin guardar los cambios?')) { ev.preventDefault(); return; }
            try { localStorage.removeItem(key); } catch (e) {}
        });
    }
    // ponche propio: se intenta mandar la ubicación (si el navegador la da)
    var pf = document.getElementById('ponchar-form');
    pf.addEventListener('submit', function (ev) {
        save();
        if (pf.dataset.go || !navigator.geolocation || !window.isSecureContext) { return; }
        ev.preventDefault();
        var b = document.getElementById('btn-ponchar'); if (b) { b.disabled = true; b.textContent = 'Ponchando…'; }
        var done = function () { pf.dataset.go = '1'; pf.submit(); };
        navigator.geolocation.getCurrentPosition(function (p) {
            pf.gps_lat.value = p.coords.latitude; pf.gps_lng.value = p.coords.longitude; pf.gps_acc.value = Math.round(p.coords.accuracy); done();
        }, done, { enableHighAccuracy: true, timeout: 6000, maximumAge: 30000 });
    });
    document.querySelectorAll('form[data-keep]').forEach(function (f) { f.addEventListener('submit', save); });

    // el cursor empieza en la primera fila sin marcar
    var first = rows.filter(function (tr) { return tr.querySelector('input[data-st]') && !status(tr); })[0];
    if (first) { first.querySelector('input[data-st]').focus(); }
})();
</script>
@endsection
