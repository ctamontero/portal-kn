@extends('layouts.app')
@section('title', 'Flotilla')
@section('content')
<div class="head"><div><h1>Flotilla</h1><p class="muted">Vehículos, choferes, combustible, mantenimiento, documentos e inspecciones.</p></div>
<div style="display:flex;gap:8px">
    <a class="btn ghost" href="{{ route('fleet.expenses') }}">Gastos @if ($alerts['pending_expenses'])<span class="badge warn">{{ $alerts['pending_expenses'] }} por aprobar</span>@endif</a>
    @if (auth()->user()->hasPermission('fleet.manage'))<a class="btn" href="{{ route('fleet.create') }}">+ Vehículo</a>@endif
</div></div>

@if ($alerts['documents']->isNotEmpty() || $alerts['maintenance']->isNotEmpty() || $alerts['not_inspected']->isNotEmpty())
    <div class="grid g2">
        @if ($alerts['documents']->isNotEmpty() || $alerts['maintenance']->isNotEmpty())
            <div class="card">
                <h2>Avisos</h2>
                @foreach ($alerts['documents'] as $d)
                    <div class="small"><span class="badge {{ $d->state() === 'expired' ? 'bad' : 'warn' }}">{{ $d->state() === 'expired' ? 'Vencido' : 'Por vencer' }}</span>
                        {{ $d->typeLabel() }} · {{ $d->vehicle?->plate ?? $d->employee?->fullName() }} · {{ $d->expires_at->format('d/m/Y') }}</div>
                @endforeach
                @foreach ($alerts['maintenance'] as $m)
                    <div class="small"><span class="badge {{ $m['state'] === 'overdue' ? 'bad' : 'warn' }}">{{ $m['state'] === 'overdue' ? 'Vencido' : 'Pronto' }}</span>
                        <a href="{{ route('fleet.show', $m['vehicle']) }}">{{ $m['vehicle']->plate }}</a> · {{ $m['plan']->name }} · {{ $m['plan']->dueText() }}</div>
                @endforeach
            </div>
        @endif
        @if ($alerts['not_inspected']->isNotEmpty())
            <div class="card">
                <h2>Sin inspección hoy</h2>
                @foreach ($alerts['not_inspected'] as $v)
                    <div class="small"><a href="{{ route('fleet.show', $v) }}">{{ $v->plate }}</a> · {{ $v->driver?->fullName() }}</div>
                @endforeach
            </div>
        @endif
    </div>
@endif

<div class="card" style="padding:0">
    <table>
        <tr><th>Código</th><th>Placa</th><th>Vehículo</th><th>Chofer</th><th>Kilometraje</th><th>Estado</th></tr>
        @forelse ($vehicles as $v)
            <tr>
                <td><a href="{{ route('fleet.show', $v) }}" class="mono">{{ $v->code }}</a></td>
                <td class="mono"><b>{{ $v->plate }}</b></td>
                <td>{{ $v->kindLabel() }} · {{ $v->brand }} {{ $v->model }} {{ $v->year }}</td>
                <td>{{ $v->driver?->fullName() ?? '—' }}</td>
                <td>{{ number_format($v->odometer_km) }} km</td>
                <td><span class="badge {{ $v->status === 'active' ? 'ok' : ($v->status === 'workshop' ? 'warn' : 'off') }}">{{ $v->statusLabel() }}</span></td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">Aún no hay vehículos.</td></tr>
        @endforelse
    </table>
</div>
@endsection
