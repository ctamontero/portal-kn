{{-- 2.10 · Red FTTH de la orden: NAP y puerto del cliente, y NAP cercanas --}}
<div class="card" id="red-ftth">
    <h2>Red FTTH</h2>
    @if ($ftth['connection'])
        @php($c = $ftth['connection'])
        <p style="margin-top:0">
            <span class="badge ok">Conectado</span>
            <b>{{ $c['nap']['label'] ?? 'NAP' }}</b>, puerto <b>{{ $c['port'] }}</b>
            @if (! $c['same_order'])<span class="muted small">(registrado en otra orden o por la oficina)</span>@endif
            @if (auth()->user()->hasPermission('ftth.view') && $c['nap'])
                · <a href="{{ route('ftth.elements.show', $c['nap']['id']) }}">ver NAP</a>
            @endif
        </p>
        @if ($c['same_order'] && auth()->user()->hasPermission('ftth.manage'))
            <details class="small"><summary>Liberar puerto</summary>
                <form method="post" action="{{ route('orders.ftth.release', $order) }}" style="display:flex;gap:6px;margin-top:6px">
                    @csrf @method('put')
                    <input type="text" name="reason" required minlength="3" maxlength="255" placeholder="Motivo (baja, cambio de NAP…)">
                    <button class="btn ghost sm" type="submit">Liberar</button>
                </form>
            </details>
        @endif
    @elseif ($order->isInstallation())
        <p class="muted" style="margin-top:0">Aún no se ha registrado en qué NAP y puerto quedó el cliente.</p>
    @endif

    @if (! $ftth['from'])
        <p class="muted small">La orden no tiene coordenadas GPS: no se pueden buscar las NAP cercanas.</p>
    @elseif (! $ftth['naps'])
        <p class="muted small">No hay NAP registradas a menos de 1 km del cliente.</p>
    @else
        <table>
            <tr><th>NAP cercanas</th><th>Distancia</th><th>Puertos libres</th><th></th></tr>
            @foreach ($ftth['naps'] as $n)
                <tr>
                    <td>@if (auth()->user()->hasPermission('ftth.view'))<a href="{{ route('ftth.elements.show', $n['id']) }}">{{ $n['label'] }}</a>@else{{ $n['label'] }}@endif
                        @if ($n['status'] !== 'active')<span class="badge off">{{ \App\Models\FtthElement::STATUSES[$n['status']] ?? $n['status'] }}</span>@endif</td>
                    <td>{{ $n['distance_m'] }} m @if (! $n['within_radius'])<span class="badge warn" title="Fuera del alcance de {{ $n['service_radius_m'] }} m">lejos</span>@endif</td>
                    <td><span class="badge {{ ['ok' => 'ok', 'few' => 'warn', 'full' => 'bad'][$n['state']] ?? 'off' }}">{{ $n['free_ports'] }} de {{ $n['total_ports'] ?? '—' }}</span></td>
                    <td><a href="{{ $n['directions_url'] }}" target="_blank" rel="noopener">Cómo llegar</a></td>
                </tr>
            @endforeach
        </table>
        @if ($ftth['can_connect'])
            @php($options = collect($ftth['naps'])->filter(fn ($n) => $n['free_list'] && $n['status'] === 'active'))
            @if ($options->isNotEmpty())
                <form method="post" action="{{ route('orders.ftth.connect', $order) }}" style="display:flex;gap:8px;margin-top:12px;flex-wrap:wrap;align-items:flex-end">
                    @csrf @method('put')
                    <div class="field" style="margin:0;flex:1;min-width:220px"><label>{{ $ftth['connection'] ? 'Cambiar a' : 'Conectar el cliente en' }}</label>
                        <select name="pick" required>
                            @foreach ($options as $n)
                                <optgroup label="{{ $n['label'] }} · {{ $n['distance_m'] }} m">
                                    @foreach ($n['free_list'] as $p)<option value="{{ $n['id'] }}-{{ $p }}">{{ $n['label'] }} — puerto {{ $p }}</option>@endforeach
                                </optgroup>
                            @endforeach
                        </select></div>
                    <button class="btn" type="submit">Guardar NAP y puerto</button>
                </form>
            @else
                <p class="muted small" style="margin-top:10px">Las NAP cercanas no tienen puertos libres{{ auth()->user()->hasPermission('ftth.manage') ? '' : ' (los de reserva los asigna la oficina)' }}.</p>
            @endif
        @endif
    @endif
</div>
