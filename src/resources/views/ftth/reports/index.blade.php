@extends('layouts.app')
@section('title', 'Reportes FTTH de técnicos')
@section('content')
<div class="head">
    <div><h1>Reportes FTTH de técnicos</h1>
        <p class="muted">Lo que los técnicos documentan en la calle desde la factibilidad: NAP existentes (puertos, daños, potencia, ubicación) y NAP nuevas.
            Revise, corrija y apruebe para incorporarlo al mapa FTTH y al Dashboard FTTH.</p></div>
</div>
<div class="tabs" style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:12px">
    @foreach (['pending' => 'Por revisar ('.$counts['pending'].')', 'approved' => 'Aprobados', 'rejected' => 'Rechazados', 'all' => 'Todos'] as $k => $label)
        <a class="btn {{ $status === $k ? '' : 'ghost' }} sm" href="{{ route('ftth.reports', ['estado' => $k]) }}">{{ $label }}</a>
    @endforeach
    @if (auth()->user()->hasPermission('ftth.manage'))
        <a class="btn ghost sm" href="{{ route('ftth.nap-checks') }}">Revisiones al cerrar órdenes{{ $counts['checks'] ? ' ('.$counts['checks'].')' : '' }}</a>
    @endif
</div>
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <tr><th>N.º</th><th>Fecha</th><th>Técnico</th><th>Tipo</th><th>NAP</th><th>Puertos libres</th><th>Daños</th><th>Potencia</th><th>Estado</th></tr>
        @forelse ($reports as $r)
            <tr>
                <td><a href="{{ route('ftth.reports.show', $r) }}"><b>{{ $r->id }}</b></a></td>
                <td class="small">{{ $r->created_at?->format('d/m/Y h:i A') }}</td>
                <td>{{ $r->reporterName() }}</td>
                <td>@if ($r->kind === 'new')<span class="badge warn">NAP nueva</span>@else Actualizar @endif</td>
                <td>{{ $r->nap_name ?: $r->element?->label() ?? '—' }}</td>
                <td>{{ $r->free_ports ?? '—' }}{{ $r->total_ports ? ' de '.$r->total_ports : '' }}</td>
                <td class="small">@if ($r->isDamaged())<span class="badge bad">{{ $r->damageLabel() }}</span>@else — @endif</td>
                <td class="small">{{ $r->power_dbm !== null ? str_replace('.', ',', (string) $r->power_dbm).' dBm · ' : '' }}{{ \App\Models\FtthReport::POWER_LEVELS[$r->power_level] ?? '—' }}</td>
                <td><span @class(['badge', 'warn' => $r->status === 'pending', 'ok' => $r->status === 'approved', 'off' => $r->status === 'rejected'])>{{ \App\Models\FtthReport::STATUSES[$r->status] }}</span></td>
            </tr>
        @empty
            <tr><td colspan="9" class="muted">No hay reportes {{ $status === 'pending' ? 'por revisar' : '' }}.</td></tr>
        @endforelse
    </table>
</div>
{{ $reports->links() }}
@endsection
