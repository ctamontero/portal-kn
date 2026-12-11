@extends('layouts.app')
@section('title', 'Brigadas del día')
@section('content')
@php($member = fn ($b, $i) => $b ? ($b->partners()[$i]->id ?? null) : null)
{{-- 2.36 · flota en uso hoy (etiqueta del teléfono en Kamsys MDM con el que entró a la app) --}}
@php($fleet = fn ($e) => $e->fleet_label && $e->fleet_at?->isToday() ? $e->fleet_label.' · desde las '.$e->fleet_at->format('h:i A') : '')
<div class="head">
    <div><h1>Brigadas del día</h1>
        <p class="muted">Quién sale con quién hoy. Al asignar una orden a una brigada, el jefe queda como técnico principal (el que cierra en DomISP)
            y sus compañeros también la ven en su app, la pueden trabajar y les cuenta en sus métricas.</p></div>
    <form method="get" style="display:flex;gap:8px;align-items:center">
        <input type="date" name="fecha" value="{{ $date->toDateString() }}" aria-label="Fecha"><button class="btn ghost" type="submit">Ver</button>
    </form>
</div>
@error('brigades')<div class="alert bad">{{ $message }}</div>@enderror
@php($inUse = $technicians->filter(fn ($t) => $fleet($t) !== ''))
@if ($date->isToday())
    <div class="card">
        <h2 style="margin-top:0">📱 Flotas en uso hoy</h2>
        @forelse ($inUse as $t)<p style="margin:2px 0"><b>{{ $t->fullName() }}</b> · flota {{ $t->fleet_label }} <span class="muted small">desde las {{ $t->fleet_at->format('h:i A') }}</span>
            @if ($link = $t->whatsappLink())<a class="small" href="{{ $link }}" target="_blank" rel="noopener">💬 WhatsApp</a>@endif</p>
        @empty<p class="muted small" style="margin:0">Ningún técnico ha iniciado sesión hoy en un teléfono de la empresa con Kamsys MDM.</p>@endforelse
    </div>
@endif
@if ($editable)
    <form method="post" action="{{ route('orders.brigades.copy') }}" style="margin-bottom:12px">@csrf
        <input type="hidden" name="fecha" value="{{ $date->toDateString() }}">
        <button class="btn ghost sm" type="submit" @if ($brigades->isNotEmpty()) onclick="return confirm('Se reemplazan las brigadas de este día por las del último día que tuvo. ¿Seguir?')" @endif>↺ Copiar las brigadas del día anterior</button>
    </form>
    <form method="post" action="{{ route('orders.brigades.save') }}">
        @csrf @method('PUT')
        <input type="hidden" name="fecha" value="{{ $date->toDateString() }}">
        <div class="card" style="padding:0;overflow-x:auto">
            <table>
                <tr><th style="width:110px">Brigada</th><th>Jefe (técnico principal)</th><th>Compañero (opcional)</th><th>Compañero (opcional)</th></tr>
                @for ($i = 0; $i < $rows; $i++)
                    @php($b = $brigades[$i] ?? null)
                    <tr>
                        <td><b>Brigada {{ $i + 1 }}</b></td>
                        <td><select name="brigades[{{ $i }}][leader]" aria-label="Jefe de la brigada {{ $i + 1 }}"><option value="">—</option>
                            @foreach ($technicians as $t)<option value="{{ $t->id }}" data-fleet="{{ $fleet($t) }}" @selected((int) old("brigades.$i.leader", $b?->leader_employee_id) === $t->id)>{{ $t->fullName() }}</option>@endforeach</select>
                            <div class="small fleet-note" style="color:var(--blue);min-height:1em"></div></td>
                        @for ($k = 0; $k < 2; $k++)
                            <td><select name="brigades[{{ $i }}][members][]" aria-label="Compañero {{ $k + 1 }} de la brigada {{ $i + 1 }}"><option value="">—</option>
                                @foreach ($technicians as $t)<option value="{{ $t->id }}" data-fleet="{{ $fleet($t) }}" @selected((int) old("brigades.$i.members.$k", $member($b, $k)) === $t->id)>{{ $t->fullName() }}</option>@endforeach</select>
                                <div class="small fleet-note" style="color:var(--blue);min-height:1em"></div></td>
                        @endfor
                    </tr>
                @endfor
            </table>
        </div>
        <div class="card"><button class="btn" type="submit">Guardar brigadas</button>
            <span class="muted small">Una brigada puede ser de un solo técnico (sin compañero). Deje la fila vacía para quitarla. Un técnico va en una sola brigada por día.</span></div>
    </form>
    <script>
    document.querySelectorAll('select[name^="brigades["]').forEach(function (sel) {
        var note = sel.parentElement.querySelector('.fleet-note');
        function show() { var o = sel.selectedOptions[0]; var f = o ? o.getAttribute('data-fleet') : ''; note.textContent = f ? '📱 Flota ' + f : ''; }
        sel.addEventListener('change', show); show();
    });
    </script>
@else
    <div class="card">
        @forelse ($brigades as $b)<p style="margin:4px 0"><b>{{ $b->name }}:</b> {{ $b->label() }}</p>@empty<p class="muted">Ese día no hubo brigadas.</p>@endforelse
    </div>
@endif
@endsection
