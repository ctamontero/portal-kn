@extends('layouts.app')
@section('title', 'Revisiones de cajas NAP')
@section('content')
<div class="head">
    <div><h1>Revisiones de cajas NAP</h1>
        <p class="muted">Lo que los técnicos encontraron en las cajas al cerrar órdenes. Los puertos ocupados o dañados sin registrar ya se anotaron solos;
            aquí quedan los puertos que el portal tiene con un cliente y el técnico vio libres o dañados: libérelos si corresponde y marque la revisión como resuelta.</p></div>
    @if (auth()->user()->hasPermission('ftth.reports'))<a class="btn ghost" href="{{ route('ftth.reports') }}">📡 Reportes desde la factibilidad</a>@endif
    <a class="btn ghost" href="{{ route('ftth.nap-checks', $all ? [] : ['todas' => 1]) }}">{{ $all ? 'Solo pendientes' : 'Ver todas' }}</a>
</div>
@error('nap')<div class="alert bad">{{ $message }}</div>@enderror
@forelse ($checks as $c)
    <div class="card">
        <div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap">
            <div><b><a href="{{ route('ftth.elements.show', $c->ftth_element_id) }}">{{ $c->element?->label() ?? 'NAP' }}</a></b>
                · {{ $c->summary() }}
                <div class="muted small">{{ $c->user?->name ?? '—' }} · {{ $c->created_at?->format('d/m/Y h:i A') }}
                    @if ($c->order) · orden <a href="{{ route('orders.show', $c->order) }}">{{ $c->order->code }}</a>@endif
                    @if ($c->notes) · «{{ $c->notes }}»@endif</div></div>
            <div>@if ($c->resolved_at)<span class="badge ok">Resuelta</span>@elseif ($c->discrepancies)<span class="badge warn">{{ count($c->discrepancies) }} por revisar</span>@else<span class="badge ok">Coincide</span>@endif</div>
        </div>
        @if ($c->discrepancies)
            <table style="margin-top:8px">
                <tr><th>Puerto</th><th>En el portal</th><th>El técnico vio</th><th></th></tr>
                @foreach ($c->discrepancies as $d)
                    @php($port = \App\Models\FtthPort::find($d['ftth_port_id'] ?? 0))
                    <tr>
                        <td>{{ $d['port'] }}</td><td>{{ $d['registered'] }}</td>
                        <td><b>{{ \App\Models\FtthNapCheck::STATES[$d['reported']] ?? $d['reported'] }}</b></td>
                        <td>@if ($port && $port->status === 'active' && ! $c->resolved_at)
                                <form method="post" action="{{ route('ftth.ports.release', $port) }}" style="display:flex;gap:6px">@csrf @method('PUT')
                                    <input name="reason" required minlength="3" maxlength="255" value="Revisión de caja: el técnico lo vio {{ mb_strtolower(\App\Models\FtthNapCheck::STATES[$d['reported']] ?? '') }}" style="min-width:220px">
                                    <button class="btn ghost sm" type="submit">Liberar</button></form>
                            @elseif ($port && $port->status !== 'active')<span class="muted small">liberado</span>@endif</td>
                    </tr>
                @endforeach
            </table>
            @unless ($c->resolved_at)
                <form method="post" action="{{ route('ftth.nap-checks.resolve', $c) }}" style="margin-top:8px">@csrf @method('PUT')
                    <button class="btn sm" type="submit">Marcar como resuelta</button></form>
            @endunless
        @endif
    </div>
@empty
    <div class="card muted">No hay revisiones {{ $all ? '' : 'pendientes' }}.</div>
@endforelse
{{ $checks->links() }}
@endsection
