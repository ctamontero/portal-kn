@extends('layouts.app')
@section('title', $employee->fullName())
@section('content')
@php($canManage = auth()->user()->hasPermission('employees.manage'))
<div class="head">
    <div><h1>{{ $employee->fullName() }}</h1>
        <p class="muted"><span class="mono">{{ $employee->code }}</span> · {{ $employee->position_title ?? 'Sin puesto' }}{{ $employee->department ? ' · '.$employee->department : '' }}
            · <span @class(['badge', 'ok' => $employee->status === 'active', 'bad' => $employee->status === 'terminated', 'off' => in_array($employee->status, ['inactive', 'suspended'])])>{{ $employee->statusLabel() }}</span>
            @if ($employee->legacy_employee_id) · <span class="badge">Migrado del portal anterior</span>@endif</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        @can('payroll.payslips')<a class="btn" href="{{ route('people.payslips.employee', $employee) }}">Comprobantes de pago</a>@endcan
        <a class="btn ghost" href="{{ route('people.employees.index') }}">Volver</a>
    </div>
</div>

<div class="grid g2" style="align-items:start">
    <form class="card" method="post" action="{{ route('people.employees.update', $employee) }}">
        @csrf @method('PUT')
        <h2>Ficha</h2>
        <fieldset @disabled(! $canManage) style="border:0;padding:0;margin:0">
            @include('people.employees._form')
            @if ($canManage)<button class="btn" type="submit">Guardar ficha</button>@endif
        </fieldset>
    </form>

    <div>
        <div class="card">
            <h2>Estado laboral</h2>
            <p class="muted small" style="margin-top:0">Ingreso: {{ $employee->hire_date?->format('d/m/Y') ?? '—' }}
                @if ($employee->termination_date) · Salida: {{ $employee->termination_date->format('d/m/Y') }}@endif</p>
            @if ($canManage)
                <form method="post" action="{{ route('people.employees.status', $employee) }}">
                    @csrf @method('PUT')
                    <div class="grid g2">
                        <div class="field"><label for="status">Nuevo estado</label>
                            <select id="status" name="status">
                                @foreach (\App\Models\Employee::STATUSES as $value => $label)
                                    <option value="{{ $value }}" @selected($employee->status === $value)>{{ $label }}</option>
                                @endforeach
                            </select></div>
                        <div class="field"><label for="termination_date">Fecha de salida</label>
                            <input id="termination_date" name="termination_date" type="date" value="{{ $employee->termination_date?->toDateString() }}"></div>
                    </div>
                    <div class="field"><label for="status_reason">Motivo</label>
                        <input id="status_reason" name="reason" type="text" required minlength="5" maxlength="500"></div>
                    <button class="btn ghost" type="submit">Cambiar estado</button>
                    <div class="muted small" style="margin-top:6px">Al pasar a Inactivo o Desvinculado se desactiva su usuario del portal.
                        La liquidación y la baja en nómina se hacen en el SICF.</div>
                </form>
            @endif
        </div>

        <div class="card">
            <h2>Usuario del portal</h2>
            @if ($employee->user)
                <p style="margin-top:0"><span class="mono">{{ $employee->user->username }}</span>
                    · {{ $employee->user->roles->pluck('name')->join(', ') ?: 'sin rol' }}
                    · @if ($employee->user->is_active)<span class="badge ok">Activo</span>@else<span class="badge off">Inactivo</span>@endif
                    @can('users.view') · <a href="{{ route('admin.users.edit', $employee->user) }}">Ver usuario</a>@endcan</p>
            @else
                <p class="muted" style="margin-top:0">Sin usuario enlazado.</p>
            @endif
            @if ($canLink)
                <form method="post" action="{{ route('people.employees.user', $employee) }}" style="display:flex;gap:8px;flex-wrap:wrap">
                    @csrf @method('PUT')
                    <select name="user_id" aria-label="Usuario" style="flex:1;min-width:200px">
                        <option value="">Sin usuario</option>
                        @foreach ($linkableUsers as $u)
                            <option value="{{ $u->id }}" @selected($employee->user?->id === $u->id)>{{ $u->username }} — {{ $u->name }}</option>
                        @endforeach
                    </select>
                    <button class="btn ghost" type="submit">Enlazar</button>
                </form>
            @endif
        </div>

        @if ($locations !== null)
            <div class="card">
                <h2 style="display:flex;justify-content:space-between;align-items:center;gap:8px">Ubicación periódica del técnico
                    <a class="btn sm" href="{{ route('people.employees.route', $employee) }}">Ver recorrido</a></h2>
                <p class="muted small" style="margin-top:0">Cada {{ config('portalkn.locations.interval_minutes') }} min, lunes a sábado de {{ config('portalkn.locations.from') }} a {{ config('portalkn.locations.to') }}, mientras tenga el portal abierto en el teléfono; y al marcar cada paso de una orden. Últimos 7 días. Solo lo ve la oficina.</p>
                @php($last = $locations->first())
                @if ($last)
                    <p><b>Última:</b> {{ $last->recorded_at->format('d/m/Y H:i') }} ({{ $last->recorded_at->diffForHumans() }})
                        · <a href="{{ $last->mapsUrl() }}" target="_blank" rel="noopener">Ver en el mapa</a>{{ $last->accuracy ? ' · ±'.$last->accuracy.' m' : '' }}</p>
                    <details><summary class="small" style="cursor:pointer">Historial ({{ $locations->count() }})</summary>
                        <table class="small" style="margin-top:8px">
                            <thead><tr><th>Fecha</th><th>Origen</th><th>Mapa</th></tr></thead>
                            @foreach ($locations as $loc)
                                <tr>
                                    <td style="white-space:nowrap">{{ $loc->recorded_at->format('d/m H:i') }}</td>
                                    <td>@if ($loc->source === 'step')Paso «{{ $loc->step }}» · @if ($loc->order)<a href="{{ route('orders.show', $loc->order) }}">{{ $loc->order->code }}</a>@endif @else Periódica @endif</td>
                                    <td><a href="{{ $loc->mapsUrl() }}" target="_blank" rel="noopener">📍</a></td>
                                </tr>
                            @endforeach
                        </table>
                    </details>
                @else
                    <p class="muted" style="margin:0">Sin ubicaciones registradas en los últimos 7 días.</p>
                @endif
            </div>
        @endif

        <div class="card">
            <h2>SICF-RD</h2>
            @if ($employee->sicf_employee_id)
                <p style="margin:0"><span class="badge ok">Enlazado</span> Empleado n.º {{ $employee->sicf_employee_id }} en el SICF
                    desde {{ $employee->sicf_linked_at?->format('d/m/Y H:i') }}.</p>
            @else
                <p class="muted" style="margin:0">Pendiente. Se enlaza cuando el SICF tiene un empleado con la cédula
                    {{ $personal && $employee->formattedDocument() ? $employee->formattedDocument() : '' }} en Nómina › Empleados. Si es nuevo, créelo primero en el SICF y toque «Enlazar ahora» (también se enlaza solo cada día y al abrir sus volantes).
                    @if ($personal && ! $employee->document_number)<br><b>Falta la cédula:</b> sin ella no se puede enlazar.@endif</p>
                @can('employees.manage')<form method="post" action="{{ route('people.employees.sicf-link-one', $employee) }}" style="margin-top:8px">@csrf<button class="btn ghost sm" type="submit">Enlazar ahora</button></form>@endcan
            @endif
        </div>

        {{-- 2.48 · inducción --}}
        @if (auth()->user()->hasPermission('training.manage') || auth()->user()->hasPermission('training.evaluate'))
            @include('people.employees._training')
        @endif

        {{-- 2.49 · acceso facial --}}
        @can('face.manage')@include('people.employees._face')@endcan

        {{-- 2.47 · perfil de puesto --}}
        @include('people.employees._position')

        {{-- 2.46 · selección y perfil de estilo de trabajo --}}
        @can('employees.work_profile')@include('people.employees._work_profile')@endcan

        {{-- 2.33 · PIN para ponchar en el teléfono de un compañero --}}
        <div class="card">
            <h2>PIN de ponche</h2>
            @if ($employee->hasPunchPin())
                <p style="margin:0"><span class="badge ok">Configurado</span> Puede ponchar en el teléfono de un compañero con su PIN y una foto.</p>
                @can('employees.manage')
                    <form method="post" action="{{ route('people.employees.pin.clear', $employee) }}" style="margin-top:8px" onsubmit="return confirm('¿Borrar el PIN? El empleado tendrá que crear uno nuevo en su app.')">@csrf @method('DELETE')
                        <button class="btn ghost sm" type="submit">Borrar PIN (olvidado)</button></form>
                @endcan
            @else
                <p class="muted" style="margin:0">Sin PIN. El empleado lo crea en su app: Asistencia → Mi PIN de ponche.</p>
            @endif
        </div>
    </div>
</div>
@endsection
