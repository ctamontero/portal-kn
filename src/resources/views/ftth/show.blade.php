@extends('layouts.app')
@section('title', $element->label())
@section('content')
<div class="head"><div><h1>{{ $element->label() }}</h1>
    <p class="muted">{{ $element->typeLabel() }} · <span class="badge {{ $element->status === 'active' ? 'ok' : ($element->status === 'planned' ? 'warn' : 'off') }}">{{ $element->statusLabel() }}</span>
        @if ($element->layer) · capa {{ $element->layer->name }}@endif</p></div>
<div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="btn ghost" href="{{ route('ftth.map', ['elemento' => $element->id]) }}">Ver en el mapa</a>
    @if ($element->latitude !== null)<a class="btn ghost" href="https://www.google.com/maps/dir/?api=1&destination={{ $element->latitude }},{{ $element->longitude }}" target="_blank" rel="noopener">Cómo llegar</a>@endif
    @if ($canManage)<a class="btn" href="{{ route('ftth.elements.edit', $element) }}">Editar</a>@endif
</div></div>

<div class="grid g2">
    <div class="card">
        <h2>Datos</h2>
        <table>
            <tr><th style="width:36%">Código</th><td class="mono">{{ $element->code ?? '—' }}</td></tr>
            @if ($element->project)<tr><th>Despliegue</th><td>@if (auth()->user()->isSuperuser())<a href="{{ route('ftth.docs.project', $element->project->id) }}">{{ $element->project->label() }}</a>@else{{ $element->project->label() }}@endif</td></tr>@endif
            @if ($element->fromElement || $element->toElement)
                <tr><th>Recorrido</th><td>@if ($element->fromElement)<a href="{{ route('ftth.elements.show', $element->fromElement) }}">{{ $element->fromElement->label() }}</a>@else ? @endif
                    → @if ($element->toElement)<a href="{{ route('ftth.elements.show', $element->toElement) }}">{{ $element->toElement->label() }}</a>@else ? @endif</td></tr>
            @endif
            @if ($element->captured_with)<tr><th>Ubicación tomada</th><td>{{ $element->captured_with === 'gps' ? 'con GPS'.($element->gps_accuracy_m !== null ? ' (±'.$element->gps_accuracy_m.' m)' : '') : 'marcada en el mapa' }}</td></tr>@endif
            <tr><th>Nombre</th><td>{{ $element->name ?? '—' }}</td></tr>
            @if ($element->geometry_type === 'Point')
                <tr><th>Ubicación</th><td class="mono">{{ $element->latitude }}, {{ $element->longitude }}</td></tr>
            @elseif ($element->geometry_type === 'LineString')
                <tr><th>Largo</th><td>{{ number_format((int) $element->length_m) }} m ({{ count($element->geometry) }} puntos)</td></tr>
            @else
                <tr><th>Zona</th><td>{{ count($element->geometry[0] ?? []) }} vértices · centro {{ $element->latitude }}, {{ $element->longitude }}</td></tr>
            @endif
            @if ($element->hasPorts())
                <tr><th>Puertos</th><td>{{ $element->total_ports ?? '—' }} @if ($element->reserved_ports)({{ $element->reserved_ports }} de reserva)@endif</td></tr>
                <tr><th>Splitter</th><td>{{ $element->splitter ?? '—' }}</td></tr>
                {{-- 2.38 · lo último que reportaron los técnicos --}}
                @if ($element->condition)<tr><th>Estado de la caja</th><td>@if ($element->condition === 'damaged')<span class="badge bad">Dañada</span> {{ $element->condition_notes }}@else<span class="badge ok">Buena</span>@endif</td></tr>@endif
                @if ($element->power_level)<tr><th>Potencia</th><td>{{ $element->power_dbm !== null ? str_replace('.', ',', (string) $element->power_dbm).' dBm · ' : '' }}{{ \App\Models\FtthReport::POWER_LEVELS[$element->power_level] ?? $element->power_level }} <span class="muted small">{{ $element->power_at?->format('d/m/Y') }}</span></td></tr>@endif
                @if ($element->checked_at)<tr><th>Última revisión</th><td>{{ $element->checked_at->format('d/m/Y h:i A') }}</td></tr>@endif
                <tr><th>Alcance</th><td>{{ $element->serviceRadius() }} m @if (! $element->service_radius_m)<span class="muted small">(el general)</span>@endif</td></tr>
            @endif
            @if ($element->geometry_type === 'LineString' && ($element->slack_m || $element->fiber_count))
                <tr><th>Fibra del tramo</th><td>{{ number_format($element->cableMeters()) }} m de cable (con {{ (int) $element->slack_m }} m de reserva)@if ($element->fiber_count) · {{ $element->fiber_count }} hilos = {{ number_format($element->fiberKm(), 3) }} km de fibra @endif</td></tr>
            @endif
            @if ($element->levelLabel())<tr><th>Nivel de la red</th><td>{{ $element->levelLabel() }}</td></tr>@endif
            @if ($element->parent)<tr><th>Se alimenta de</th><td><a href="{{ route('ftth.elements.show', $element->parent) }}">{{ $element->parent->label() }}</a></td></tr>@endif
            @if ($element->brand || $element->model)<tr><th>Equipo</th><td>{{ trim($element->brand.' '.$element->model) }}@if ($element->datasheet_url) · <a href="{{ $element->datasheet_url }}" target="_blank" rel="noopener">ficha técnica</a>@endif</td></tr>@endif
            @if ($element->cable_type)<tr><th>Tipo de cable</th><td>{{ \App\Models\FtthElement::CABLE_TYPES[$element->cable_type] ?? $element->cable_type }}</td></tr>@endif
            @if ($element->splice_capacity)<tr><th>Empalmes</th><td>{{ (int) $element->splices_used }} de {{ $element->splice_capacity }}</td></tr>@endif
            @if ($element->mounting)<tr><th>Montaje</th><td>{{ \App\Models\FtthElement::MOUNTINGS[$element->mounting] ?? $element->mounting }}</td></tr>@endif
            @if ($element->installed_at)<tr><th>Instalado</th><td>{{ $element->installed_at->format('d/m/Y') }}</td></tr>@endif
            <tr><th>Dirección</th><td>{{ $element->address ?? '—' }}</td></tr>
            @if ($element->notes)<tr><th>Notas</th><td style="white-space:pre-line">{{ $element->notes }}</td></tr>@endif
        </table>
        @if ($canManage)
            <form method="post" action="{{ route('ftth.elements.destroy', $element) }}" style="margin-top:12px" onsubmit="return confirm('¿Quitar este elemento del mapa?')">
                @csrf @method('delete')
                <button class="btn ghost sm" type="submit" @disabled($active->isNotEmpty())>Quitar del mapa</button>
                @if ($active->isNotEmpty())<span class="muted small">Tiene clientes conectados.</span>@endif
            </form>
        @endif
    </div>

    @if ($near->isNotEmpty())
        <div class="card">
            <h2>NAP cercanas</h2>
            <table>
                @foreach ($near as $n)
                    <tr><td><a href="{{ route('ftth.elements.show', $n) }}">{{ $n->label() }}</a></td><td>{{ $n->distance_m }} m</td>
                        <td><span class="badge {{ ['ok' => 'ok', 'few' => 'warn', 'full' => 'bad'][$n->portState()] ?? 'off' }}">{{ $n->freePorts() }} libres</span></td></tr>
                @endforeach
            </table>
        </div>
    @endif
</div>

@if ($element->hasPorts() && $element->total_ports)
    <div class="card">
        <h2>Puertos · {{ $active->count() }} ocupados, {{ $element->freePorts() }} libres</h2>
        <div class="ftth-ports">
            @for ($p = 1; $p <= $element->total_ports; $p++)
                @php($row = $active->get($p))
                <div @class(['ftth-port', 'used' => $row])>
                    <b>Puerto {{ $p }}</b>
                    @if ($row)
                        {{ $row->nic ?? '—' }}<div class="small">{{ $row->client_name }}</div>
                        @if ($row->order)<div class="small"><a href="{{ route('orders.show', $row->order) }}">{{ $row->order->code }}</a></div>@endif
                        @if ($canManage)
                            <details class="small"><summary>Liberar</summary>
                                <form method="post" action="{{ route('ftth.ports.release', $row) }}">
                                    @csrf @method('put')
                                    <input type="text" name="reason" required minlength="3" maxlength="255" placeholder="Motivo">
                                    <button class="btn ghost sm" type="submit">Liberar</button>
                                </form>
                            </details>
                        @endif
                    @else
                        <span class="muted small">Libre</span>
                    @endif
                </div>
            @endfor
        </div>

        @if ($canManage && $free)
            <form method="post" action="{{ route('ftth.ports.connect', $element) }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end;margin-top:14px">
                @csrf
                <div class="field" style="margin:0"><label>Puerto</label><select name="port">@foreach ($free as $p)<option value="{{ $p }}" @selected((int) old('port') === $p)>{{ $p }}</option>@endforeach</select></div>
                <div class="field" style="margin:0"><label>NIC</label><input type="text" name="nic" value="{{ old('nic') }}" maxlength="60"></div>
                <div class="field" style="margin:0;flex:1;min-width:180px"><label>Cliente</label><input type="text" name="client_name" value="{{ old('client_name') }}" maxlength="190" placeholder="Si no hay NIC"></div>
                <div class="field" style="margin:0;flex:1;min-width:180px"><label>Nota</label><input type="text" name="notes" value="{{ old('notes') }}" maxlength="500"></div>
                <button class="btn" type="submit">Conectar</button>
            </form>
            <p class="muted small" style="margin:6px 0 0">Si el cliente ya estaba en otro puerto, ese se libera solo (queda en el historial).</p>
        @endif
    </div>

    @if ($history->isNotEmpty())
        <div class="card">
            <h2>Historial de puertos</h2>
            <table>
                <tr><th>Puerto</th><th>Cliente</th><th>Conectado</th><th>Liberado</th></tr>
                @foreach ($history as $h)
                    <tr><td>{{ $h->port }}</td><td>{{ $h->nic }} {{ $h->client_name }}</td>
                        <td class="small">{{ $h->connected_at?->format('d/m/Y H:i') }} · {{ $h->connector?->username }}</td>
                        <td class="small">{{ $h->released_at?->format('d/m/Y H:i') }} · {{ $h->releaser?->username }}<div class="muted">{{ $h->release_reason }}</div></td></tr>
                @endforeach
            </table>
        </div>
    @endif
@endif
@include('ftth._network')
@endsection
