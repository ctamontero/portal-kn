@extends('layouts.app')
@section('title', 'Documentación de la red')
@section('content')
@php($canManage = auth()->user()->hasPermission('ftth.manage'))
<div class="head">
    <div><h1>Documentación de la red</h1>
        <p class="muted">Cada despliegue queda documentado: cajas NAP, de distribución y de empalme, ODF, central, fibras con sus hilos y distancias, postes, empalmes, fotos, mapa y diagrama.</p></div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
        @if ($canManage)<a class="btn" href="{{ route('ftth.register') }}">+ Registrar en la red</a>@endif
        <a class="btn ghost" href="{{ route('ftth.docs.project', 'red') }}">Toda la red</a>
        <a class="btn ghost" href="{{ route('ftth.map') }}">Mapa</a>
    </div>
</div>

@include('ftth.docs._summary', ['summary' => $summary])

<div class="card" style="padding:0">
    <h2 style="padding:12px 14px 0">Despliegues</h2>
    <table>
        <tr><th>Despliegue</th><th>Zona</th><th>Estado</th><th>Fechas</th><th>Elementos</th></tr>
        @forelse ($projects as $p)
            <tr>
                <td><a href="{{ route('ftth.docs.project', $p->id) }}"><b>{{ $p->label() }}</b></a></td>
                <td>{{ $p->zone ?? '—' }}</td>
                <td><span class="badge {{ ['building' => 'warn', 'done' => 'ok', 'planned' => 'off'][$p->status] ?? 'off' }}">{{ $p->statusLabel() }}</span></td>
                <td class="small">{{ $p->started_on?->format('d/m/Y') ?? '—' }} → {{ $p->finished_on?->format('d/m/Y') ?? '…' }}</td>
                <td>{{ $p->elements_count }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">Todavía no hay despliegues. Cree uno y elíjalo al registrar para que todo quede agrupado.</td></tr>
        @endforelse
    </table>
    @if ($unassigned)<p class="muted small" style="padding:0 14px 12px">{{ $unassigned }} elemento(s) de la red no están en ningún despliegue (por ejemplo, lo importado de Google Earth). Se pueden asignar desde «Toda la red».</p>@endif
</div>

@if ($canManage)
    <div class="card">
        <h2>Nuevo despliegue</h2>
        <form method="post" action="{{ route('ftth.projects.store') }}" class="grid" style="grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px;align-items:end">
            @csrf
            <div class="field" style="margin:0"><label>Código</label><input name="code" maxlength="40" value="{{ old('code') }}" placeholder="DSP-ANDRES-01" style="text-transform:uppercase"></div>
            <div class="field" style="margin:0"><label>Nombre</label><input name="name" maxlength="190" value="{{ old('name') }}" required placeholder="Expansión calle Duarte"></div>
            <div class="field" style="margin:0"><label>Zona / sector</label><input name="zone" maxlength="190" value="{{ old('zone') }}"></div>
            <div class="field" style="margin:0"><label>Estado</label><select name="status">@foreach (\App\Models\FtthProject::STATUSES as $k => $v)<option value="{{ $k }}" @selected(old('status', 'building') === $k)>{{ $v }}</option>@endforeach</select></div>
            <div class="field" style="margin:0"><label>Inicio</label><input type="date" name="started_on" value="{{ old('started_on', today()->toDateString()) }}"></div>
            <button class="btn" type="submit">Crear</button>
        </form>
        @error('name')<p class="err">{{ $message }}</p>@enderror
    </div>
@endif
@endsection
