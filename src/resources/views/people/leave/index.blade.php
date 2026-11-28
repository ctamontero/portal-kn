@extends('layouts.app')
@section('title', 'Permisos y vacaciones')
@section('content')
<div class="head"><div><h1>Permisos y vacaciones</h1><p class="muted">Un solo nivel de aprobación. Nadie decide su propia solicitud.</p></div></div>
<div class="tabs">
    @foreach (['pending' => 'Pendientes', 'approved' => 'Aprobadas', 'rejected' => 'Rechazadas', 'cancelled' => 'Canceladas', 'todas' => 'Todas'] as $k => $v)
        <a href="{{ route('people.leave.index', ['estado' => $k]) }}" @class(['on' => $tab === $k])>{{ $v }}@if ($k !== 'todas' && ($counts[$k] ?? 0)) ({{ $counts[$k] }})@endif</a>
    @endforeach
</div>
@forelse ($requests as $r)
    <div class="card">
        <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
            <div>
                <b>{{ $r->employee->fullName() }}</b> <span class="muted small">{{ $r->employee->code }} · {{ $r->employee->position_title }}</span>
                <div>{{ $r->typeLabel() }} · <b>{{ $r->start_date->format('d/m/Y') }}@if (! $r->start_date->eq($r->end_date)) al {{ $r->end_date->format('d/m/Y') }}@endif</b> · {{ $r->days }} día(s) laborable(s)</div>
                <div class="muted small">Pedida el {{ $r->created_at->format('d/m/Y H:i') }}</div>
            </div>
            <span class="badge {{ $r->badge() }}" style="align-self:flex-start">{{ $r->statusLabel() }}</span>
        </div>
        <p style="margin:10px 0">{{ $r->reason }}</p>
        @if ($r->earned_from && $r->earned_to)<p class="small" style="margin:0 0 6px">Corresponden al año trabajado del {{ $r->earned_from->format('d/m/Y') }} al {{ $r->earned_to->format('d/m/Y') }}.</p>@endif
        @if ($r->type === 'vacaciones' && isset($balances[$r->id]))
            @php($b = $balances[$r->id])
            <p class="small {{ $b['eligible'] && $b['available'] >= $r->days ? 'muted' : '' }}" @style(['color:var(--bad)' => ! $b['eligible'] || $b['available'] < $r->days])>Saldo: {{ $b['message'] }}</p>
        @endif
        @if ($r->isPending())
            <form method="post" action="{{ route('people.leave.decide', $r) }}" class="grid" style="grid-template-columns:1fr auto auto;gap:8px;align-items:end">
                @csrf @method('put')
                <div><label for="note{{ $r->id }}">Nota (obligatoria si rechaza)</label><input type="text" id="note{{ $r->id }}" name="note" maxlength="500"></div>
                <button class="btn" name="decision" value="approve" type="submit">Aprobar</button>
                <button class="btn danger" name="decision" value="reject" type="submit">Rechazar</button>
            </form>
        @endif
        @if (auth()->user()->hasPermission('leave.edit') && in_array($r->status, ['pending', 'approved'], true) && ! $r->end_date->lt(today()))
            <details style="margin-top:10px"><summary class="small" style="cursor:pointer">Cambiar fechas</summary>
                <form method="post" action="{{ route('people.leave.reschedule', $r) }}" class="grid" style="grid-template-columns:160px 160px 1fr auto;gap:8px;align-items:end;margin-top:8px">
                    @csrf @method('put')
                    <div><label>Desde</label><input type="date" name="start_date" value="{{ $r->start_date->toDateString() }}" required></div>
                    <div><label>Hasta</label><input type="date" name="end_date" value="{{ $r->end_date->toDateString() }}"></div>
                    <div><label>Nota</label><input type="text" name="note" maxlength="500"></div>
                    <button class="btn ghost" type="submit">Guardar fechas</button>
                </form>
                <p class="muted small">Los días laborables se recalculan con el horario del empleado y los feriados. En vacaciones, si deja «Hasta» vacío se mantienen los mismos días desde la nueva fecha.</p>
            </details>
        @endif
        @if (! $r->isPending() && $r->decided_at)
            <p class="muted small" style="margin:0">{{ $r->statusLabel() }} por {{ $r->decider?->label() }} el {{ $r->decided_at->format('d/m/Y H:i') }}@if ($r->decision_note) — {{ $r->decision_note }}@endif</p>
        @endif
        @if ($r->type === 'vacaciones')
            <p class="small" style="margin:8px 0 0"><a href="{{ route('people.leave.letter', [$r, 'solicitud']) }}" target="_blank">Solicitud (PDF)</a>
                @if ($r->letterKind()) · <a href="{{ route('people.leave.letter', [$r, 'respuesta']) }}" target="_blank">{{ \App\Domain\SelfService\LeaveLetters::TITLES[$r->letterKind()] }} (PDF)</a>@endif</p>
        @endif
    </div>
@empty
    <div class="card muted">No hay solicitudes en esta lista.</div>
@endforelse
{{ $requests->links() }}
@endsection
