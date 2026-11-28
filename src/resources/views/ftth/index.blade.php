@extends('layouts.app')
@section('title', 'Elementos FTTH')
@section('content')
<div class="head"><div><h1>Elementos de la red</h1><p class="muted">NAP, OLT, mufas, postes, rutas de fibra y zonas de cobertura.</p></div>
<div style="display:flex;gap:8px">
    <a class="btn ghost" href="{{ route('ftth.map') }}">Mapa</a>
    @if ($canManage)<a class="btn" href="{{ route('ftth.elements.create') }}">+ Elemento</a>@endif
</div></div>

<form method="get" class="card" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
    <div class="field" style="margin:0"><label>Buscar</label><input type="text" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Código, nombre, NIC o cliente" maxlength="80"></div>
    <div class="field" style="margin:0"><label>Tipo</label><select name="tipo"><option value="">Todos</option>
        @foreach (\App\Models\FtthElement::TYPES as $k => $v)<option value="{{ $k }}" @selected(($filters['tipo'] ?? '') === $k)>{{ $v }}</option>@endforeach</select></div>
    <div class="field" style="margin:0"><label>Capa</label><select name="capa"><option value="">Todas</option>
        @foreach ($layers as $l)<option value="{{ $l->id }}" @selected((int) ($filters['capa'] ?? 0) === $l->id)>{{ $l->name }}</option>@endforeach</select></div>
    <div class="field" style="margin:0"><label>Estado</label><select name="estado"><option value="">Todos</option>
        @foreach (\App\Models\FtthElement::STATUSES as $k => $v)<option value="{{ $k }}" @selected(($filters['estado'] ?? '') === $k)>{{ $v }}</option>@endforeach</select></div>
    <div class="field" style="margin:0"><label>Puertos (NAP)</label><select name="puertos"><option value="">—</option>
        @foreach (['ok' => 'Con libres', 'few' => '2 o menos libres', 'full' => 'Llenas'] as $k => $v)<option value="{{ $k }}" @selected(($filters['puertos'] ?? '') === $k)>{{ $v }}</option>@endforeach</select></div>
    <button class="btn" type="submit">Filtrar</button>
</form>

<div class="card" style="padding:0">
    <table>
        <tr><th>Elemento</th><th>Tipo</th><th>Capa</th><th>Puertos</th><th>Estado</th><th></th></tr>
        @forelse ($elements as $e)
            <tr>
                <td><a href="{{ route('ftth.elements.show', $e) }}"><b>{{ $e->label() }}</b></a>@if ($e->address)<div class="muted small">{{ $e->address }}</div>@endif</td>
                <td>{{ $e->typeLabel() }}@if ($e->length_m)<div class="muted small">{{ number_format($e->length_m) }} m</div>@endif</td>
                <td class="small">{{ $e->layer?->name ?? '—' }}</td>
                <td>@if ($e->total_ports)<span class="badge {{ ['ok' => 'ok', 'few' => 'warn', 'full' => 'bad'][$e->portState()] ?? 'off' }}">{{ $e->usedPorts() }}/{{ $e->total_ports }} · {{ $e->freePorts() }} libres</span>@else<span class="muted">—</span>@endif</td>
                <td><span class="badge {{ $e->status === 'active' ? 'ok' : ($e->status === 'planned' ? 'warn' : 'off') }}">{{ $e->statusLabel() }}</span></td>
                <td><a class="small" href="{{ route('ftth.map', ['elemento' => $e->id]) }}">En el mapa</a></td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">No hay elementos con esos filtros.</td></tr>
        @endforelse
    </table>
</div>
{{ $elements->links() }}
@endsection
