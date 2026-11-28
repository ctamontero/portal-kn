@extends('layouts.app')
@section('title', 'Solicitudes del sitio')
@section('content')
<div class="head"><div><h1>Solicitudes del sitio</h1><p class="muted">Lo que llega desde la página pública: servicio nuevo, contacto y soporte.</p></div>
@if (auth()->user()->hasPermission('site.manage'))<a class="btn ghost" href="{{ route('site.admin.settings') }}">Contenido del sitio</a>@endif</div>
<div class="tabs">
    @foreach (\App\Models\SiteRequest::STATUSES + ['todas' => 'Todas'] as $k => $v)
        <a href="{{ route('site.requests.index', ['estado' => $k]) }}" @class(['on' => $status === $k])>{{ $v }} <span class="muted small">{{ $k === 'todas' ? $counts->sum() : ($counts[$k] ?? 0) }}</span></a>
    @endforeach
</div>
<div class="card" style="padding:0">
    <table>
        <tr><th>Solicitud</th><th>Cliente</th><th>Cobertura</th><th>Estado</th><th>Recibida</th></tr>
        @forelse ($requests as $r)
            <tr>
                <td><a href="{{ route('site.requests.show', $r) }}"><b>{{ $r->code }}</b></a><div class="muted small">{{ \App\Models\SiteRequest::KINDS[$r->kind] ?? $r->kind }}{{ $r->plan ? ' · '.$r->plan : '' }}</div></td>
                <td>{{ $r->name }}<div class="small">@include('partials.phone', ['phone' => $r->phone])</div></td>
                <td>@if ($r->coverage)<span class="badge {{ $r->coverage === 'available' ? 'ok' : ($r->coverage === 'outside' ? 'bad' : 'warn') }}">{{ \App\Models\SiteRequest::COVERAGE[$r->coverage] }}</span>@else<span class="muted small">sin ubicación</span>@endif</td>
                <td><span class="badge {{ $r->badge() }}">{{ $r->statusLabel() }}</span></td>
                <td class="small">{{ $r->created_at?->format('d/m/Y H:i') }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">No hay solicitudes aquí.</td></tr>
        @endforelse
    </table>
</div>
{{ $requests->links() }}
@endsection
