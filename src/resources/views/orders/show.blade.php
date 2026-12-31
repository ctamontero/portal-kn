@extends('layouts.app')
@section('title', $order->code)
@section('content')
@php($step = $order->fieldStep())
@php($fieldMode = $canWork && ! $canManage)
<div class="head">
    <div><h1>{{ $order->code }} · {{ $order->client_name ?? $order->title }}</h1>
        <p class="muted">{{ $order->type->name }}
            @if ($order->domisp_order_id) · Ticket DomISP #{{ $order->domisp_order_id }}@endif
            · @include('orders._status')</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        @if (auth()->user()->hasPermission('chat.use'))
            {{-- 2.42 · conversación de la orden en KN Chat --}}
            <a class="btn" href="{{ route('chat.order', $order) }}">💬 Conversación de la orden</a>
        @endif
        <a class="btn ghost" href="{{ auth()->user()->hasPermission('orders.view') ? route('orders.index') : route('orders.mine') }}">Volver</a>
    </div>
</div>

@if ($canManage && $order->remote_close_state && $order->remote_close_state !== 'closed')
    <div class="alert warn">
        <b>DomISP pendiente:</b> {{ $order->remote_close_error ?? 'el cierre se enviará en la próxima sincronización.' }}
        <form method="post" action="{{ route('orders.retry-close', $order) }}" style="display:inline">@csrf<button class="btn sm ghost" type="submit">Reintentar ahora</button></form>
    </div>
@endif

@if ($surveyPending && $canManage)
    @include('orders._survey')
@endif
@include('orders._close')

{{-- Avance de la orden: 5 pasos --}}
@if ($order->assigned_employee_id && ! in_array($order->status, ['cancelled']))
    <ol class="steps">
        @foreach (\App\Models\WorkOrder::STEPS as $key => $label)
            @php($n = $loop->iteration)
            @php($current = $order->stepNumber())
            <li @class([
                'done' => $order->status === 'completed' || ($current && $n < $current),
                'now' => $step === $key,
            ])><span>{{ $n }}</span>{{ $label }}</li>
        @endforeach
    </ol>
@endif

<div class="grid g2" style="align-items:start">
    <div>
        {{-- ===================== Paso actual del técnico ===================== --}}
        @if ($fieldMode && $order->isOpen())
            <div class="card step-card" data-step-card data-step="{{ $step }}"
                 data-step-at="{{ ($order->step_at ?? $order->assigned_at ?? $order->updated_at)?->getTimestamp() }}"
                 data-now="{{ now()->getTimestamp() }}" data-reminder="{{ $reminderMinutes }}">
                @switch($step)
                    @case('en_route')
                        <h2>Paso 1 · Salir hacia el cliente</h2>
                        <p class="muted">Marque cuando salga hacia la dirección del cliente.</p>
                        <form method="post" action="{{ route('orders.advance', $order) }}" data-step-action data-gps>@csrf @method('PUT')
                            <input type="hidden" name="to" value="en_route"><button class="btn big" type="submit">Marcar «En camino»</button></form>
                        @break
                    @case('in_progress')
                        <h2>Paso 2 · Llegada y trabajo</h2>
                        <p class="muted">Marque cuando llegue y empiece a trabajar.</p>
                        <form method="post" action="{{ route('orders.advance', $order) }}" data-step-action data-gps>@csrf @method('PUT')
                            <input type="hidden" name="to" value="in_progress"><button class="btn big" type="submit">Marcar «En trabajo»</button></form>
                        @break
                    @case('evidence')
                        <h2>Paso 3 · Evidencias</h2>
                        <p class="muted">Tome las fotos del trabajo (equipo, conexión, potencia, instalación terminada).</p>
                        @include('orders._evidence_form')
                        <p class="small" style="margin:14px 0 8px"><b>{{ $order->evidence->count() }}</b> foto(s) guardada(s).</p>
                        @include('orders._signature', ['signable' => true])
                        <form method="post" action="{{ route('orders.evidence.confirm', $order) }}" data-step-action data-gps style="margin-top:14px">@csrf @method('PUT')
                            <button class="btn big" type="submit" @disabled($order->evidence->isEmpty() || ! $order->signatureReady())>Listo, continuar</button>
                            @if (! $order->signatureReady())<p class="muted small">Falta la firma del cliente (o marcar «Cliente no presente»).</p>@endif</form>
                        @break
                    @case('resolution')
                        <h2>Paso 4 · Qué se hizo</h2>
                        <form method="post" action="{{ route('orders.resolution', $order) }}" data-step-action data-gps>@csrf @method('PUT')
                            <div class="field"><label for="resolution">Describa el trabajo realizado</label>
                                <textarea id="resolution" name="resolution" rows="4" required minlength="5" maxlength="2000">{{ old('resolution', $order->resolution) }}</textarea></div>
                            <button class="btn big" type="submit">Guardar y continuar</button></form>
                        @break
                    @case('complete')
                        <h2>Paso 5 · Completar orden</h2>
                        @include('orders._nap_check')
                        <p style="white-space:pre-line;background:var(--soft);padding:10px;border-radius:8px">{{ $order->resolution }}</p>
                        <p class="muted small">{{ $order->evidence->count() }} foto(s) de evidencia.
                            @if ($order->domisp_order_id && $order->type->domisp_closable) Al completar se cierra también el ticket en DomISP.@endif</p>
                        <form method="post" action="{{ route('orders.complete', $order) }}" data-step-action data-gps>@csrf @method('PUT')
                            <button class="btn big" type="submit">Completar orden</button></form>
                        @break
                    @case('postponed')
                        <h2>Orden pospuesta</h2>
                        <p>Hasta {{ $order->postponed_until?->format('d/m/Y') }} — {{ $order->postpone_reason }}</p>
                        <p class="muted small">Al reanudar, sigue en el paso donde quedó.</p>
                        <form method="post" action="{{ route('orders.resume', $order) }}" data-gps>@csrf @method('PUT')
                            <button class="btn big" type="submit">Reanudar</button></form>
                        @break
                @endswitch

                @if (in_array($step, ['en_route', 'in_progress', 'evidence', 'resolution', 'complete']))
                    <details style="margin-top:16px"><summary class="small" style="cursor:pointer">Posponer</summary>
                        <form method="post" action="{{ route('orders.postpone', $order) }}" style="margin-top:10px" data-gps>
                            @csrf @method('PUT')
                            <div class="grid g2">
                                <div class="field"><label for="until">Hasta</label><input id="until" name="until" type="date" required min="{{ now()->toDateString() }}"></div>
                                <div class="field"><label for="p_reason">Motivo</label><input id="p_reason" name="reason" type="text" required minlength="5" maxlength="500"></div>
                            </div>
                            <button class="btn ghost sm" type="submit">Posponer</button>
                            <p class="muted small">Queda guardado hasta donde avanzó.</p>
                        </form>
                    </details>
                @endif
            </div>
        @endif

        <div class="card">
            <h2>Cliente</h2>
            <table>
                <tr><th style="width:34%">Cliente</th><td>{{ $order->client_name ?? '—' }}</td></tr>
                <tr><th>NIC</th><td class="mono">{{ $order->nic ?? '—' }}</td></tr>
                @if ($revealed)
                    <tr><th>Teléfono</th><td>@include('partials.phone', ['phone' => $order->client_phone])</td></tr>
                    <tr><th>Dirección</th><td>{{ $order->address ?? '—' }}@if ($order->location_reference)<div class="muted small">{{ $order->location_reference }}</div>@endif</td></tr>
                    @if ($order->latitude !== null)<tr><th>GPS</th><td class="mono">{{ $order->latitude }}, {{ $order->longitude }}</td></tr>@endif
                    <tr><th>Zona · plan</th><td>{{ $order->zone ?? '—' }} · {{ $order->plan_name ?? '—' }}</td></tr>
                @elseif ($locked)
                    <tr><th>Zona · plan</th><td>{{ $order->zone ?? '—' }} · {{ $order->plan_name ?? '—' }}</td></tr>
                @endif
            </table>
            @if ($locked)
                <p class="muted small" style="margin-bottom:0">Orden {{ mb_strtolower($order->statusLabel()) }}: bloqueada. Deja de mostrarse a medianoche.</p>
            @elseif (! $revealed)
                <p class="muted small" style="margin-bottom:0">La dirección, el mapa y los datos técnicos aparecen al marcar «En camino».</p>
            @else
                @if ($order->mapsUrl())
                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px">
                        <a class="btn" href="{{ $order->directionsUrl() }}" target="_blank" rel="noopener">🧭 Cómo llegar</a>
                        <a class="btn ghost" href="{{ $order->mapsUrl() }}" target="_blank" rel="noopener">Ver en Google Maps</a>
                    </div>
                    @if ($order->latitude === null)<p class="muted small">Sin coordenadas GPS en DomISP: el mapa busca por la dirección.</p>@endif
                @endif

                @if ($domispReady && $order->nic)
                    @if ($lookup === null)
                        <a class="btn sm ghost" style="margin-top:12px" href="{{ route('orders.show', [$order, 'consultar' => 1]) }}">{{ $office ? 'Consultar servicio y deuda en DomISP' : 'Ver datos técnicos del servicio' }}</a>
                    @elseif ($lookup['error'])
                        <div class="alert bad" style="margin-top:12px">{{ $lookup['error'] }}</div>
                    @else
                        <div style="margin-top:12px">
                            <h3 class="small muted" style="text-transform:uppercase;letter-spacing:.08em">{{ $office ? 'Servicio (DomISP, ahora)' : 'Servicio y equipo (DomISP, ahora)' }}</h3>
                            @include('orders._kv', ['data' => $lookup['service']])
                            @if ($office && $lookup['debt'] !== null)
                                <h3 class="small muted" style="text-transform:uppercase;letter-spacing:.08em;margin-top:10px">Deuda</h3>
                                @include('orders._kv', ['data' => $lookup['debt']])
                            @endif
                        </div>
                    @endif
                @endif
            @endif
        </div>

        <div class="card">
            <h2>Trabajo</h2>
            <p style="margin-top:0"><b>{{ $order->title }}</b></p>
            <p style="white-space:pre-line">{{ $order->description ?? 'Sin descripción.' }}</p>
            <table>
                <tr><th style="width:34%">Abierta</th><td>{{ $order->opened_at?->format('d/m/Y H:i') ?? '—' }}</td></tr>
                <tr><th>Vence</th><td @style(['color:var(--bad);font-weight:600' => $order->isOverdue()])>{{ $order->due_at?->format('d/m/Y H:i') ?? ($order->isOpen() ? 'Empieza a contar al marcar «En camino»' : '—') }}
                    <span class="muted small">(plazo {{ $order->type->slaLabel() }})</span>
                    @if ($order->isOverdue())<div class="flag-overdue">🚩 Vencida</div>@endif
                    @if ($unstarted)<div class="badge warn">⏰ Sin salir: asignada hace más de {{ $unstartedHours }} h</div>@endif</td></tr>
                @if ($order->en_route_at)<tr><th>En camino</th><td>{{ $order->en_route_at->format('d/m/Y H:i') }}</td></tr>@endif
                <tr><th>Técnico</th><td>{{ $order->technician?->fullName() ?? 'Sin asignar' }}
                    {{-- 2.37 · WhatsApp al técnico: al número de la flota que usa ahora en Kamsys Agents (o al de su ficha) --}}
                    @if ($office)
                        @foreach (collect([$order->technician])->concat($order->members)->filter() as $w)
                            @if ($link = $w->whatsappLink('Hola '.$w->first_name.', sobre la orden '.$order->code.' ('.($order->client_name ?? $order->title).'): '))
                                <a class="small" href="{{ $link }}" target="_blank" rel="noopener" title="{{ $w->fleetToday() ? 'Flota '.$w->fleetToday() : 'Teléfono de su ficha' }}">💬 {{ $order->members->isNotEmpty() ? $w->first_name : 'WhatsApp' }}</a>
                            @endif
                        @endforeach
                    @endif
                    @if ($order->members->isNotEmpty())<div class="small">Con: {{ $order->members->map->fullName()->implode(', ') }}{{ $order->brigade ? ' ('.$order->brigade->name.')' : '' }}</div>@endif</td></tr>
                @if ($order->started_at)<tr><th>Inicio</th><td>{{ $order->started_at->format('d/m/Y H:i') }}</td></tr>@endif
                @if ($order->status === 'postponed')<tr><th>Pospuesta hasta</th><td>{{ $order->postponed_until?->format('d/m/Y') }} — {{ $order->postpone_reason }}</td></tr>@endif
                @if ($order->completed_at)<tr><th>{{ $order->status === 'cancelled' ? 'Cancelada' : 'Completada' }}</th><td>{{ $order->completed_at->format('d/m/Y H:i') }}<div style="white-space:pre-line">{{ $order->resolution }}</div></td></tr>@endif
            </table>
        </div>

        @if (! ($surveyPending && $canManage) && $office)
            @include('orders._survey')
        @endif
        @if ($napCheck && ! $fieldMode)
            <div class="card">@include('orders._nap_check')</div>
        @endif
        @if ($ftth)
            @include('ftth._order', ['ftth' => $ftth, 'order' => $order])
        @endif
        @if ($whatsapp)
            @include('messaging._send', $whatsapp)
        @endif

        @if (! $locked)
        <div class="card">
            <h2>Evidencias</h2>
            <div class="evidence-grid">
                @forelse ($order->evidence as $ev)
                    <a href="{{ route('orders.evidence.show', [$order, $ev]) }}" target="_blank" title="{{ $ev->caption ?? $ev->original_name }}">
                        @if ($ev->isImage())<img src="{{ route('orders.evidence.show', [$order, $ev]) }}" alt="{{ $ev->caption }}" loading="lazy">@else<span class="badge">Archivo</span>@endif
                    </a>
                @empty
                    <p class="muted" style="margin:0">Sin evidencias.</p>
                @endforelse
            </div>
            @if ($canManage)
                <div style="margin-top:12px">@include('orders._evidence_form')</div>
            @endif
            @if (! $fieldMode || ! $order->isOpen() || $step !== 'evidence')
                @include('orders._signature', ['signable' => $canManage])
            @endif
            @if ($canManage && $order->awaitsNoSignatureApproval())
                <form method="post" action="{{ route('orders.approve-no-signature', $order) }}" style="margin-top:8px">@csrf @method('PUT')
                    <button class="btn sm" type="submit">Aprobar sin firma</button></form>
            @endif
            @php($isInstall = $order->isInstallation())
            <p style="margin:12px 0 0;display:flex;gap:6px;flex-wrap:wrap">
                <a class="btn ghost sm" href="{{ route('orders.document', $order) }}">{{ $isInstall ? '📝 Contrato de servicio' : '📝 Hoja de servicio técnico' }}{{ $order->document ? ' · '.$order->document->number : '' }}</a>
                @if ($order->document)<a class="btn ghost sm" target="_blank" href="{{ route('orders.document.pdf', [$order, 'doc' => $isInstall ? 'contract' : 'support']) }}">PDF</a>@endif
                @if ($office)<a class="btn ghost sm" href="{{ route('orders.receipt', $order) }}" target="_blank">📄 Constancia de servicio (PDF)</a>@endif
            </p>
        </div>
        @endif
    </div>

    <div>
        {{-- ===================== Panel de la oficina ===================== --}}
        @if ($canManage && $order->isOpen())
            <div class="card">
                <h2>Oficina</h2>
                <form method="post" action="{{ route('orders.assign', $order) }}" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px">
                    @csrf @method('PUT')
                    <select name="assignee" aria-label="Técnico o brigada" required style="flex:1;min-width:180px">
                        <option value="">Elegir brigada o técnico…</option>
                        @if ($brigades->isNotEmpty())
                            <optgroup label="Brigadas de hoy">
                                @foreach ($brigades as $b)<option value="b:{{ $b->id }}" @selected($order->brigade_id === $b->id)>{{ $b->label() }}</option>@endforeach
                            </optgroup>
                        @endif
                        <optgroup label="Técnico solo">
                            @foreach ($technicians as $t)<option value="e:{{ $t->id }}" @selected(! $order->brigade_id && $order->assigned_employee_id === $t->id)>{{ $t->fullName() }}{{ $t->position_title ? ' · '.$t->position_title : '' }}</option>@endforeach
                        </optgroup>
                    </select>
                    <button class="btn" type="submit">{{ $order->assigned_employee_id ? 'Reasignar' : 'Asignar' }}</button>
                </form>
                <p class="muted small">Reasignar reinicia la secuencia del técnico en el paso 1.</p>

                @php($next = \App\Models\WorkOrder::FIELD_FLOW[$order->status] ?? [])
                @foreach ($next as $to)
                    <form method="post" action="{{ route('orders.advance', $order) }}" style="display:inline">@csrf @method('PUT')
                        <input type="hidden" name="to" value="{{ $to }}"><button class="btn ghost sm" type="submit">Marcar «{{ \App\Models\WorkOrder::STATUSES[$to] }}»</button></form>
                @endforeach

                @if (in_array($order->status, ['assigned', 'en_route', 'in_progress']))
                    <details style="margin:12px 0"><summary class="small" style="cursor:pointer">Completar desde la oficina</summary>
                        <form method="post" action="{{ route('orders.complete', $order) }}" style="margin-top:10px">
                            @csrf @method('PUT')
                            <div class="field"><label for="o_resolution">Qué se hizo</label>
                                <textarea id="o_resolution" name="resolution" rows="3" required minlength="5" maxlength="2000">{{ old('resolution', $order->resolution) }}</textarea></div>
                            <button class="btn" type="submit">Completar orden</button>
                        </form>
                    </details>
                @endif

                @if ($order->status === 'postponed')
                    <form method="post" action="{{ route('orders.resume', $order) }}" style="margin:12px 0">@csrf @method('PUT')<button class="btn ghost" type="submit">Reanudar</button></form>
                @else
                    <details style="margin:12px 0"><summary class="small" style="cursor:pointer">Posponer</summary>
                        <form method="post" action="{{ route('orders.postpone', $order) }}" style="margin-top:10px">
                            @csrf @method('PUT')
                            <div class="grid g2">
                                <div class="field"><label for="ou">Hasta</label><input id="ou" name="until" type="date" required min="{{ now()->toDateString() }}"></div>
                                <div class="field"><label for="or">Motivo</label><input id="or" name="reason" type="text" required minlength="5" maxlength="500"></div>
                            </div>
                            <button class="btn ghost sm" type="submit">Posponer</button>
                        </form>
                    </details>
                @endif

                <details><summary class="small" style="cursor:pointer">Cancelar orden</summary>
                    <form method="post" action="{{ route('orders.cancel', $order) }}" style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap">
                        @csrf @method('PUT')
                        <input name="reason" type="text" placeholder="Motivo" required minlength="5" maxlength="500" style="flex:1;min-width:180px">
                        <button class="btn danger sm" type="submit">Cancelar orden</button>
                    </form>
                    <p class="muted small">Cancelar no cierra el ticket en DomISP.</p>
                </details>
            </div>
        @endif

        <div class="card">
            <h2>Historia</h2>
            @if ($canManage)
                <form method="post" action="{{ route('orders.note', $order) }}" style="display:flex;gap:8px;margin-bottom:14px">
                    @csrf
                    <input name="text" type="text" placeholder="Agregar una nota" required minlength="2" maxlength="2000" style="flex:1">
                    <button class="btn ghost sm" type="submit">Agregar</button>
                </form>
            @endif
            <ol class="timeline">
                @foreach ($order->events as $ev)
                    <li>
                        <div class="small"><b>{{ $ev->label() }}</b>
                            @if ($ev->to_status) → {{ \App\Models\WorkOrder::STATUSES[$ev->to_status] ?? $ev->to_status }}@endif
                            @if (($ev->details['to'] ?? null) && $ev->type === 'assigned') · {{ $ev->details['to'] }}@endif
                        </div>
                        @if ($ev->comment)<div class="small" style="white-space:pre-line">{{ $ev->comment }}</div>@endif
                        <div class="muted small">{{ $ev->user?->username ?? 'sistema' }} · {{ $ev->created_at->format('d/m/Y H:i') }}
                            @if ($seeGps && isset($ev->details['gps']) && (auth()->user()->isSuperuser() || ! $ev->user?->isSuperuser()))
                                · <a href="https://www.google.com/maps/search/?api=1&query={{ $ev->details['gps']['lat'] }}%2C{{ $ev->details['gps']['lng'] }}" target="_blank" rel="noopener">📍 ubicación{{ isset($ev->details['gps']['acc']) ? ' (±'.$ev->details['gps']['acc'].' m)' : '' }}</a>
                            @endif</div>
                    </li>
                @endforeach
            </ol>
        </div>
    </div>
</div>

{{-- Aviso si el técnico no marca el siguiente paso a tiempo --}}
@if ($fieldMode && $order->isOpen() && $step !== 'postponed')
    <dialog id="step-reminder" class="reminder">
        <h2>¿Sigue con la orden {{ $order->code }}?</h2>
        <p data-reminder-text>Han pasado más de {{ $reminderMinutes }} minutos sin marcar el siguiente paso.</p>
        <p><b>Siguiente paso: {{ \App\Models\WorkOrder::STEPS[$step] ?? '' }}</b></p>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button class="btn" type="button" data-reminder-go>Ir al paso</button>
            <button class="btn ghost" type="button" data-reminder-later>Recordarme en {{ $reminderMinutes }} min</button>
        </div>
    </dialog>
@endif
<script src="{{ asset('js/orders.js') }}?v={{ config('portalkn.version') }}" defer></script>
@endsection
