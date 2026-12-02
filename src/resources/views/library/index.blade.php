@extends('layouts.app')
@section('title', 'Biblioteca')
@section('content')
<div class="head"><div><h1>Biblioteca</h1><p class="muted">Reglamentos, políticas, procedimientos y formularios de la empresa.</p></div>
@if ($canManage)<a class="btn" href="{{ route('library.create') }}">+ Documento</a>@endif</div>

@if ($pending)
    <div class="alert warn">Tiene {{ $pending }} documento(s) por leer y aceptar.</div>
@endif

<form method="get" class="card" style="display:flex;gap:8px;flex-wrap:wrap;align-items:flex-end">
    <div class="field" style="margin:0"><label>Buscar</label><input type="text" name="q" value="{{ $filters['q'] ?? '' }}" maxlength="80"></div>
    <div class="field" style="margin:0"><label>Categoría</label><select name="categoria"><option value="">Todas</option>
        @foreach ($categories as $c)<option @selected(($filters['categoria'] ?? '') === $c)>{{ $c }}</option>@endforeach</select></div>
    @if ($canManage)
        <div class="field" style="margin:0"><label>Estado</label><select name="estado"><option value="">Todos</option>
            @foreach (\App\Models\LibraryDocument::STATUSES as $k => $v)<option value="{{ $k }}" @selected(($filters['estado'] ?? '') === $k)>{{ $v }}</option>@endforeach</select></div>
    @endif
    <button class="btn" type="submit">Filtrar</button>
</form>

@forelse ($groups as $category => $docs)
    <div class="card" style="padding:0">
        <h2 style="padding:14px 16px 0">{{ $category }}</h2>
        <table>
            @foreach ($docs as $d)
                <tr>
                    <td><a href="{{ $d->isGuide() ? route('kb.guide', $d) : route('library.show', $d) }}"><b>{{ $d->title }}</b></a>@if ($d->isGuide()) <span class="badge off">Guía KB</span>@endif
                        <div class="muted small">{{ $d->code ? $d->code.' · ' : '' }}versión {{ $d->version ?: '—' }}{{ $d->published_at ? ' · '.$d->published_at->format('d/m/Y') : '' }}</div></td>
                    <td style="width:220px">
                        @if ($d->status !== 'active')<span class="badge {{ $d->status === 'archived' ? 'off' : 'warn' }}">{{ $d->statusLabel() }}</span>
                        @elseif ($d->requires_ack)
                            @if ($acked->has($d->id.'-'.$d->version))<span class="badge ok">Leído y aceptado</span>@else<span class="badge warn">Por leer y aceptar</span>@endif
                        @endif
                        @if ($d->audience === 'roles' && $canManage)<span class="badge off">Restringido</span>@endif
                    </td>
                    <td style="width:110px">@if ($d->hasFile())<a href="{{ route('library.download', $d) }}">Descargar</a>@endif</td>
                </tr>
            @endforeach
        </table>
    </div>
@empty
    <div class="card muted">No hay documentos{{ $filters ? ' con esos filtros' : ' publicados todavía' }}.</div>
@endforelse
@endsection
