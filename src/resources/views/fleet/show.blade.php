@extends('layouts.app')
@section('title', $vehicle->plate)
@section('content')
@php($manage = auth()->user()->hasPermission('fleet.manage'))
<div class="head"><div><h1>{{ $vehicle->code }} · {{ $vehicle->plate }}</h1>
    <p class="muted">{{ $vehicle->kindLabel() }} · {{ $vehicle->brand }} {{ $vehicle->model }} {{ $vehicle->year }} · {{ $vehicle->color }} · {{ \App\Models\Vehicle::FUELS[$vehicle->fuel_type] ?? '' }} · <b>{{ number_format($vehicle->odometer_km) }} km</b> · {{ $vehicle->statusLabel() }}</p></div>
<div style="display:flex;gap:8px">@if ($manage)<a class="btn ghost" href="{{ route('fleet.edit', $vehicle) }}">Editar</a>@endif<a class="btn ghost" href="{{ route('fleet.index') }}">Volver</a></div></div>

<div class="grid g2">
    <div class="card">
        <h2>Chofer</h2>
        <p style="margin-top:0"><b>{{ $vehicle->driver?->fullName() ?? 'Sin asignar' }}</b>@if ($vehicle->assigned_at) <span class="muted small">desde {{ $vehicle->assigned_at->format('d/m/Y') }}</span>@endif</p>
        @foreach ($licenses as $l)
            <div class="small">Licencia {{ $l->number }} · vence {{ $l->expires_at?->format('d/m/Y') ?? '—' }} @if (in_array($l->state(), ['expired', 'soon'], true))<span class="badge {{ $l->state() === 'expired' ? 'bad' : 'warn' }}">{{ $l->state() === 'expired' ? 'vencida' : 'por vencer' }}</span>@endif</div>
        @endforeach
        @if ($manage)
            <form method="post" action="{{ route('fleet.assign', $vehicle) }}" style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
                @csrf @method('put')
                <select name="employee_id" style="flex:1;min-width:180px"><option value="">— Sin chofer —</option>
                    @foreach ($employees as $e)<option value="{{ $e->id }}" @selected($vehicle->assigned_employee_id === $e->id)>{{ $e->fullName() }}</option>@endforeach</select>
                <input type="text" name="note" placeholder="Nota (opcional)" maxlength="500" style="flex:1">
                <button class="btn" type="submit">Asignar</button>
            </form>
        @endif
        @if ($vehicle->assignments->isNotEmpty())
            <details style="margin-top:10px"><summary class="small" style="cursor:pointer">Historial de asignación</summary>
                <table>@foreach ($vehicle->assignments as $a)<tr><td>{{ $a->employee?->fullName() ?? '—' }}</td><td class="small">{{ $a->from_at->format('d/m/Y') }} – {{ $a->to_at?->format('d/m/Y') ?? 'hoy' }}</td><td class="small">{{ $a->odometer_start !== null ? number_format($a->odometer_start) : '' }}{{ $a->odometer_end !== null ? ' → '.number_format($a->odometer_end).' km' : '' }}</td></tr>@endforeach</table>
            </details>
        @endif
    </div>
    <div class="card">
        <h2>Documentos</h2>
        <table>
            @forelse ($vehicle->documents as $d)
                <tr><td>{{ $d->typeLabel() }} {{ $d->number }}</td><td>{{ $d->expires_at?->format('d/m/Y') ?? 'sin vencimiento' }}</td>
                    <td>@if ($d->state() === 'expired')<span class="badge bad">Vencido</span>@elseif ($d->state() === 'soon')<span class="badge warn">Por vencer</span>@endif
                        @if ($d->file_path) <a class="small" href="{{ route('fleet.file', ['documento', $d->id]) }}" target="_blank">ver</a>@endif</td></tr>
            @empty
                <tr><td class="muted">Sin documentos.</td></tr>
            @endforelse
        </table>
        @if ($manage)
            <details style="margin-top:10px"><summary class="small" style="cursor:pointer">Agregar documento (o licencia del chofer)</summary>
                <form method="post" action="{{ route('fleet.documents.store') }}" enctype="multipart/form-data" style="margin-top:8px">
                    @csrf
                    <div class="grid" style="grid-template-columns:1fr 1fr;gap:8px">
                        <div><label>Tipo</label><select name="type">@foreach (\App\Models\FleetDocument::TYPES as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
                        <div><label>De</label><select name="vehicle_id"><option value="{{ $vehicle->id }}">Este vehículo</option><option value="">El chofer (licencia)</option></select></div>
                        <div><label>Número</label><input type="text" name="number" maxlength="60"></div>
                        <div><label>Vence</label><input type="date" name="expires_at"></div>
                    </div>
                    @if ($vehicle->assigned_employee_id)<input type="hidden" name="employee_id" value="" data-driver="{{ $vehicle->assigned_employee_id }}">@endif
                    <div class="field" style="margin-top:8px"><input type="file" name="file" accept="image/*,.pdf"></div>
                    <button class="btn ghost" type="submit">Guardar documento</button>
                </form>
                <script>
                document.querySelectorAll('select[name=vehicle_id]').forEach(function (s) {
                  s.addEventListener('change', function () { var h = s.form.querySelector('input[name=employee_id]'); if (h) h.value = s.value ? '' : h.dataset.driver; });
                });
                </script>
            </details>
        @endif
    </div>
</div>

<div class="grid g2">
    <div class="card">
        <h2>Mantenimiento programado</h2>
        <table>
            @forelse ($vehicle->plans as $p)
                @php($st = $p->state($vehicle->odometer_km))
                <tr><td>{{ $p->name }}<div class="muted small">cada {{ collect([$p->every_km ? number_format($p->every_km).' km' : null, $p->every_days ? $p->every_days.' días' : null])->filter()->implode(' o ') }}</div>
                        @if ($p->tasks)<div class="small" style="white-space:pre-wrap;margin-top:4px"><b>Trabajos:</b> {{ $p->tasks }}</div>@endif
                        @if ($manage)
                            <details style="margin-top:6px"><summary class="small" style="cursor:pointer">Editar</summary>
                                <form method="post" action="{{ route('fleet.plans.update', [$vehicle, $p]) }}" class="grid" style="grid-template-columns:1fr 1fr;gap:8px;margin-top:6px">
                                    @csrf @method('put')
                                    <div style="grid-column:1 / -1"><label>Nombre</label><input type="text" name="name" required maxlength="120" value="{{ $p->name }}"></div>
                                    <div style="grid-column:1 / -1"><label>Trabajos a realizar</label><textarea name="tasks" rows="3" maxlength="3000">{{ $p->tasks }}</textarea></div>
                                    <div><label>Cada (km)</label><input type="text" inputmode="numeric" name="every_km" value="{{ $p->every_km }}"></div>
                                    <div><label>Cada (días)</label><input type="text" inputmode="numeric" name="every_days" value="{{ $p->every_days }}"></div>
                                    <div><label>Último a los (km)</label><input type="text" inputmode="numeric" name="last_km" value="{{ $p->last_km }}"></div>
                                    <div><label>Última fecha</label><input type="date" name="last_date" value="{{ $p->last_date?->toDateString() }}"></div>
                                    <div><label>Estado</label><select name="active"><option value="1" @selected($p->active)>Activo</option><option value="0" @selected(! $p->active)>Pausado</option></select></div>
                                    <div style="align-self:end"><button class="btn ghost sm" type="submit">Guardar</button></div>
                                </form>
                            </details>
                        @endif
                    </td>
                    <td class="small">Próximo: {{ $p->dueText() }}@if ($p->alerted_at)<div class="muted">Aviso enviado {{ $p->alerted_at->format('d/m H:i') }}</div>@endif</td>
                    <td><span class="badge {{ ['overdue' => 'bad', 'soon' => 'warn'][$st] ?? 'ok' }}">{{ ['overdue' => 'Vencido', 'soon' => 'Pronto'][$st] ?? 'Al día' }}</span>@unless ($p->active) <span class="badge">Pausado</span>@endunless</td></tr>
            @empty
                <tr><td class="muted">Sin planes. Ej.: cambio de aceite cada 3,000 km.</td></tr>
            @endforelse
        </table>
        @if ($manage)
            <details style="margin-top:10px"><summary class="small" style="cursor:pointer">Agregar plan</summary>
                <form method="post" action="{{ route('fleet.plans.store', $vehicle) }}" class="grid" style="grid-template-columns:1fr 1fr;gap:8px;margin-top:8px">
                    @csrf
                    <div><label>Nombre</label><input type="text" name="name" required maxlength="120" placeholder="Cambio de aceite"></div>
                    <div style="grid-column:1 / -1"><label>Trabajos a realizar</label><textarea name="tasks" rows="3" maxlength="3000" placeholder="Cambio de aceite 15W-40 y filtro, revisar frenos, presión de gomas, niveles"></textarea></div>
                    <div><label>Cada (km)</label><input type="text" inputmode="numeric" name="every_km"></div>
                    <div><label>Cada (días)</label><input type="text" inputmode="numeric" name="every_days"></div>
                    <div><label>Último a los (km)</label><input type="text" inputmode="numeric" name="last_km" value="{{ $vehicle->odometer_km }}"></div>
                    <div><label>Última fecha</label><input type="date" name="last_date" value="{{ today()->toDateString() }}"></div>
                    <div style="align-self:end"><button class="btn ghost" type="submit">Guardar plan</button></div>
                </form>
            </details>
        @endif
    </div>
    <div class="card">
        <h2>Mantenimientos y reparaciones</h2>
        <table>
            @forelse ($maintenance as $m)
                <tr><td>{{ $m->performed_at->format('d/m/Y') }}</td><td>{{ $m->kindLabel() }}: {{ $m->description }}<div class="muted small">{{ $m->workshop }}{{ $m->odometer_km ? ' · '.number_format($m->odometer_km).' km' : '' }}</div></td>
                    <td class="mono">{{ number_format($m->amount, 2) }}</td><td><span class="badge {{ $m->badge() }}">{{ $m->statusLabel() }}</span>@if ($m->invoice_path) <a class="small" href="{{ route('fleet.file', ['mantenimiento', $m->id]) }}" target="_blank">factura</a>@endif</td></tr>
            @empty
                <tr><td class="muted">Sin registros.</td></tr>
            @endforelse
        </table>
        @if ($manage)
            <details style="margin-top:10px"><summary class="small" style="cursor:pointer">Registrar mantenimiento o reparación</summary>
                <form method="post" action="{{ route('fleet.maintenance', $vehicle) }}" enctype="multipart/form-data" style="margin-top:8px">
                    @csrf
                    <div class="grid" style="grid-template-columns:1fr 1fr;gap:8px">
                        <div><label>Tipo</label><select name="kind">@foreach (\App\Models\MaintenanceRecord::KINDS as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
                        <div><label>Plan (si aplica)</label><select name="maintenance_plan_id"><option value="">—</option>@foreach ($vehicle->plans as $p)<option value="{{ $p->id }}">{{ $p->name }}</option>@endforeach</select></div>
                        <div><label>Fecha</label><input type="date" name="performed_at" value="{{ today()->toDateString() }}" max="{{ today()->toDateString() }}" required></div>
                        <div><label>Kilometraje</label><input type="text" inputmode="numeric" name="odometer_km" value="{{ $vehicle->odometer_km }}"></div>
                        <div><label>Taller</label><input type="text" name="workshop" maxlength="120"></div>
                        <div><label>Monto (RD$)</label><input type="text" inputmode="decimal" name="amount" required></div>
                        <div><label>Pago</label><select name="payment">@foreach (\App\Models\MaintenanceRecord::PAYMENTS as $k => $v)<option value="{{ $k }}">{{ $v }}</option>@endforeach</select></div>
                        <div><label>Factura</label><input type="file" name="invoice" accept="image/*,.pdf"></div>
                    </div>
                    <div class="field" style="margin-top:8px"><label>Qué se hizo</label><textarea name="description" rows="2" required minlength="3" maxlength="1000"></textarea></div>
                    <button class="btn ghost" type="submit">Registrar</button>
                </form>
            </details>
        @endif
    </div>
</div>

<div class="grid g2">
    <div class="card">
        <h2>Combustible</h2>
        <table>
            <tr><th>Fecha</th><th>Chofer</th><th>Gal.</th><th>Monto</th><th>Km</th><th>Km/gal</th><th></th></tr>
            @forelse ($fuel as $f)
                <tr><td class="small">{{ $f->loaded_at->format('d/m H:i') }}</td><td class="small">{{ $f->employee?->fullName() }}</td><td>{{ (float) $f->gallons }}</td>
                    <td class="mono">{{ number_format($f->amount, 2) }}</td><td>{{ number_format($f->odometer_km) }}</td><td>{{ $f->kmPerGallon() ?? '—' }}</td>
                    <td><span class="badge {{ $f->badge() }}">{{ $f->statusLabel() }}</span>@if ($f->receipt_path) <a class="small" href="{{ route('fleet.file', ['combustible', $f->id]) }}" target="_blank">recibo</a>@endif
                        @if ($f->status === 'rejected')
                            @if ($f->review_note)<div class="small muted">Rechazo: {{ $f->review_note }}</div>@endif
                            @if (auth()->user()->isSuperuser())
                                <details style="margin-top:4px"><summary class="small" style="cursor:pointer">Eliminar</summary>
                                    <form method="post" action="{{ route('fleet.expenses.destroy', ['combustible', $f->id]) }}" style="display:grid;gap:6px;margin-top:6px;min-width:220px"
                                          onsubmit="return confirm('¿Eliminar esta carga rechazada? Queda documentada en «Eliminados» y en la auditoría.')">
                                        @csrf @method('delete')
                                        <textarea name="reason" rows="2" required minlength="10" maxlength="500" placeholder="Por qué se elimina (duplicada, error de registro…)"></textarea>
                                        <button class="btn danger sm" type="submit">Eliminar carga</button>
                                    </form>
                                </details>
                            @endif
                        @endif
                    </td></tr>
            @empty
                <tr><td colspan="7" class="muted">Sin cargas.</td></tr>
            @endforelse
        </table>
        @if ($deletedFuel->isNotEmpty())
            <details style="margin-top:10px"><summary class="small" style="cursor:pointer">Cargas eliminadas ({{ $deletedFuel->count() }})</summary>
                <table class="small" style="margin-top:6px">
                    @foreach ($deletedFuel as $d)
                        <tr><td>{{ $d->loaded_at->format('d/m/Y') }} · {{ number_format($d->amount, 2) }}</td><td>{{ $d->delete_reason }}<div class="muted">{{ $d->deleted_at?->format('d/m/Y H:i') }} · {{ $d->deleter?->label() }}</div></td></tr>
                    @endforeach
                </table>
            </details>
        @endif
        @if ($manage)
            <details style="margin-top:10px"><summary class="small" style="cursor:pointer">Registrar carga desde la oficina</summary>
                <div style="margin-top:8px">@include('fleet._fuel_form', ['action' => route('fleet.fuel', $vehicle), 'office' => true])</div>
            </details>
        @endif
    </div>
    <div class="card">
        <h2>Inspecciones</h2>
        <table>
            @forelse ($inspections as $i)
                <tr><td class="small">{{ $i->inspected_at->format('d/m H:i') }}</td><td class="small">{{ $i->employee?->fullName() }}</td><td>{{ number_format($i->odometer_km) }} km</td>
                    <td>@if ($i->has_issues)<span class="badge bad">Falla</span> <span class="small">{{ implode(', ', array_map(fn ($k) => \App\Models\VehicleInspection::ITEMS[$k] ?? $k, $i->failures())) }}</span>@else<span class="badge ok">Bien</span>@endif
                        @if ($i->notes)<div class="muted small">{{ $i->notes }}</div>@endif
                        @foreach ((array) $i->photos as $n => $ph) <a class="small" href="{{ route('fleet.file', ['inspeccion', $i->id, $n]) }}" target="_blank">foto {{ $n + 1 }}</a>@endforeach</td></tr>
            @empty
                <tr><td class="muted">Sin inspecciones.</td></tr>
            @endforelse
        </table>
    </div>
</div>
@endsection
