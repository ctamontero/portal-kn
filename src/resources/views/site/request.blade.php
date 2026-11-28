@extends('layouts.app')
@section('title', $r->code)
@section('content')
<div class="head"><div><h1>{{ $r->code }} · {{ $r->name }}</h1>
    <p class="muted">{{ \App\Models\SiteRequest::KINDS[$r->kind] ?? $r->kind }} · recibida {{ $r->created_at?->format('d/m/Y H:i') }} · <span class="badge {{ $r->badge() }}">{{ $r->statusLabel() }}</span></p></div>
<a class="btn ghost" href="{{ route('site.requests.index') }}">Solicitudes</a></div>
<div class="grid g2" style="align-items:start">
    <div class="card">
        <table>
            <tr><th style="width:35%">Teléfono</th><td>@include('partials.phone', ['phone' => $r->phone])</td></tr>
            @if ($r->email)<tr><th>Correo</th><td><a href="mailto:{{ $r->email }}">{{ $r->email }}</a></td></tr>@endif
            <tr><th>Dirección</th><td>{{ $r->address ?? '—' }}</td></tr>
            <tr><th>Plan</th><td>{{ $r->plan ?? '—' }}</td></tr>
            <tr><th>Ubicación</th><td>@if ($r->latitude !== null)<a href="https://www.google.com/maps?q={{ $r->latitude }},{{ $r->longitude }}" target="_blank" rel="noopener">{{ $r->latitude }}, {{ $r->longitude }}</a>
                @if (auth()->user()->hasPermission('ftth.view')) · <a href="{{ route('ftth.map') }}">mapa FTTH</a>@endif @else — @endif</td></tr>
            <tr><th>Cobertura</th><td>{{ $r->coverage ? \App\Models\SiteRequest::COVERAGE[$r->coverage] : '—' }}</td></tr>
            @if ($r->message)<tr><th>Mensaje</th><td style="white-space:pre-line">{{ $r->message }}</td></tr>@endif
        </table>
        <form method="post" action="{{ route('site.requests.update', $r) }}" style="margin-top:14px">
            @csrf @method('put')
            <div class="field"><label>Estado</label><select name="status">@foreach (\App\Models\SiteRequest::STATUSES as $k => $v)<option value="{{ $k }}" @selected($r->status === $k)>{{ $v }}</option>@endforeach</select></div>
            <div class="field"><label>Notas</label><textarea name="notes" rows="3" maxlength="1000">{{ $r->notes }}</textarea></div>
            <button class="btn" type="submit">Guardar</button>
            @if ($r->handler)<span class="muted small">Última gestión: {{ $r->handler->username }}, {{ $r->handled_at?->format('d/m/Y H:i') }}</span>@endif
        </form>
    </div>
    @include('messaging._send', $whatsapp)
</div>
@endsection
