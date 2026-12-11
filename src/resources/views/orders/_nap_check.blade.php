{{-- 2.35 · Actualizar la caja NAP al cerrar la orden: el técnico marca cada puerto como libre, ocupado o dañado. --}}
@if ($napCheck && $napCheck['mode'] !== 'off')
<div class="nap-check" id="caja-nap" style="margin-top:14px;padding:12px;border:1px solid var(--line);border-radius:10px;background:#fbfcff">
    <h3 style="margin:0 0 6px">📦 Actualizar caja NAP @if ($napCheck['required'])<span class="badge warn">obligatorio</span>@else<span class="muted small">(opcional)</span>@endif</h3>
    @if ($napCheck['done'])
        <p style="margin:0 0 6px"><span class="badge ok">✔ Actualizada</span> {{ $napCheck['done']['nap'] }} · {{ $napCheck['done']['summary'] }} · {{ $napCheck['done']['at'] }}
            @if ($napCheck['done']['differences'])<span class="badge warn">{{ $napCheck['done']['differences'] }} diferencia(s) para la oficina</span>@endif</p>
    @endif
    @error('nap')<div class="alert bad">{{ $message }}</div>@enderror
    @if (! $napCheck['nap'])
        <p class="muted small" style="margin:0">No hay una caja NAP registrada para este cliente ni cerca de sus coordenadas.</p>
    @else
        @php($nap = $napCheck['nap'])
        <p class="small" style="margin:0 0 6px"><b>{{ $nap['label'] }}</b> · {{ $nap['total_ports'] }} puertos
            @if ($nap['checked_at'])<span class="muted">· última revisión {{ $nap['checked_at'] }}</span>@endif</p>
        @if ($napCheck['others'])
            <form method="get" action="{{ route('orders.show', $order) }}#caja-nap" class="small" style="margin-bottom:6px">
                ¿Es otra caja? <select name="nap" onchange="this.form.submit()"><option value="">{{ $nap['label'] }}</option>
                    @foreach ($napCheck['others'] as $o)<option value="{{ $o['id'] }}">{{ $o['label'] }} · {{ $o['distance_m'] }} m</option>@endforeach</select>
            </form>
        @endif
        @if ($napCheck['can_check'])
        <form method="post" action="{{ route('orders.nap-check', $order) }}" data-gps>
            @csrf
            <input type="hidden" name="nap_id" value="{{ $nap['id'] }}">
            @if (in_array('ports', $napCheck['fields'], true))
                <p class="muted small" style="margin:0 0 6px">Marque cómo está cada puerto en la caja. Lo que no coincida con lo registrado lo revisa la oficina.</p>
                <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:6px">
                    @foreach ($nap['ports'] as $p)
                        <label style="border:1px solid var(--line);border-radius:8px;padding:6px;background:#fff">
                            <b>Puerto {{ $p['port'] }}</b>
                            <select name="ports[{{ $p['port'] }}]" style="width:100%;margin-top:4px">
                                @foreach ($napCheck['states'] as $k => $label)<option value="{{ $k }}" @selected(old('ports.'.$p['port'], $p['registered']) === $k)>{{ $label }}</option>@endforeach
                            </select>
                            <span class="muted small">{{ $p['client'] ? 'Portal: '.$p['client'] : ($p['unregistered'] ? 'Portal: ocupado sin registrar' : ($p['registered'] === 'damaged' ? 'Portal: dañado' : 'Portal: libre')) }}</span>
                        </label>
                    @endforeach
                </div>
            @endif
            @if (in_array('condition', $napCheck['fields'], true))
                <div class="field" style="margin-top:8px"><label>Estado de la caja</label>
                    <select name="condition"><option value="">—</option>@foreach ($napCheck['conditions'] as $k => $label)<option value="{{ $k }}" @selected(old('condition') === $k)>{{ $label }}</option>@endforeach</select></div>
            @endif
            @if (in_array('notes', $napCheck['fields'], true))
                <div class="field" style="margin-top:8px"><label>Observaciones</label><input name="notes" maxlength="500" value="{{ old('notes') }}"></div>
            @endif
            <button class="btn" type="submit" style="margin-top:8px">Guardar caja NAP</button>
        </form>
        @endif
    @endif
</div>
@endif
