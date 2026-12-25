{{-- 2.47 · perfil de puesto de la ficha --}}
@php($pos = $employee->jobPosition)
@if ($pos || auth()->user()->hasPermission('positions.manage'))
<div class="card">
    <h2>Perfil de puesto</h2>
    @if ($pos)
        <p style="margin:0 0 6px"><b>{{ $pos->name }}</b> <span class="mono muted small">{{ $pos->code }}</span>
            @can('positions.view') · <a class="small" href="{{ route('people.positions.show', $pos) }}">ver el perfil</a>@endcan</p>
        <p class="muted small" style="margin:0">Reporta a: {{ $pos->reportsTo?->name ?? ($pos->definition['reports_to'] ?? '—') }}</p>
    @else
        <p class="muted small" style="margin:0 0 6px">Sin perfil de puesto asignado.</p>
    @endif
    @can('positions.manage')
        @php($all = \App\Models\JobPosition::where('is_active', true)->orWhere('id', $employee->job_position_id)->orderBy('sort')->orderBy('name')->get(['id', 'code', 'name']))
        <form method="post" action="{{ route('people.employees.position', $employee) }}" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px">@csrf @method('PUT')
            <select name="job_position_id"><option value="">— Sin perfil —</option>@foreach ($all as $o)<option value="{{ $o->id }}" @selected($o->id === $employee->job_position_id)>{{ $o->name }}</option>@endforeach</select>
            <button class="btn ghost sm" type="submit">Asignar</button></form>
    @endcan
</div>
@endif
