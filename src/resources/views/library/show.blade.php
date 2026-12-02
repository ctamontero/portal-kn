@extends('layouts.app')
@section('title', $document->title)
@section('content')
<div class="head"><div><h1>{{ $document->title }}</h1>
    <p class="muted">{{ $document->category }}{{ $document->code ? ' · '.$document->code : '' }} · versión {{ $document->version ?: '—' }}
        @if ($document->status !== 'active')· <span class="badge {{ $document->status === 'archived' ? 'off' : 'warn' }}">{{ $document->statusLabel() }}</span>@endif</p></div>
<div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="btn ghost" href="{{ route('library.index') }}">Biblioteca</a>
    @if ($canManage)<a class="btn" href="{{ route('library.edit', $document) }}">Editar / nueva versión</a>@endif
</div></div>

<div class="grid g2">
    <div class="card">
        @if ($document->description)<p style="white-space:pre-line;margin-top:0">{{ $document->description }}</p>@endif
        @if ($document->hasFile())
            <p style="margin-top:0"><b>{{ $document->file_name }}</b> <span class="muted small">{{ $document->humanSize() }}</span></p>
            <div style="display:flex;gap:8px;flex-wrap:wrap">
                @if (str_ends_with(strtolower((string) $document->file_name), '.pdf'))<a class="btn ghost" href="{{ route('library.download', [$document, 'ver' => 1]) }}" target="_blank" rel="noopener">Ver</a>@endif
                <a class="btn ghost" href="{{ route('library.download', $document) }}">Descargar</a>
            </div>
        @else
            <div class="alert warn" style="margin:0">Falta subir el archivo de este documento.</div>
        @endif

        @if ($document->requires_ack && $document->status === 'active' && $document->version)
            <hr style="border:none;border-top:1px solid var(--line);margin:16px 0">
            @if ($ack)
                <p style="margin:0"><span class="badge ok">Leído y aceptado</span> el {{ $ack->acknowledged_at->format('d/m/Y H:i') }} (versión {{ $ack->version }}).</p>
            @else
                <form method="post" action="{{ route('library.ack', $document) }}">
                    @csrf
                    <label style="display:flex;gap:8px;align-items:flex-start;margin-bottom:10px"><input type="checkbox" required style="margin-top:4px">
                        <span>Leí el documento «{{ $document->title }}» (versión {{ $document->version }}) y acepto su contenido.</span></label>
                    <button class="btn" type="submit">Leí y acepto</button>
                </form>
            @endif
        @endif
    </div>

    @if ($canManage)
        <div class="card">
            <h2>Gestión</h2>
            <table>
                <tr><th style="width:40%">Dirigido a</th><td>{{ $document->audience === 'roles' ? collect($document->roles)->map(fn ($r) => $roleNames[$r] ?? $r)->implode(', ') : 'Todos los usuarios' }}</td></tr>
                <tr><th>Constancia de lectura</th><td>{{ $document->requires_ack ? 'Sí' : 'No' }}</td></tr>
                <tr><th>Actualizado</th><td>{{ $document->updated_at?->format('d/m/Y H:i') }} · {{ $document->updater?->username }}</td></tr>
            </table>
            <form method="post" action="{{ route('kb.classify', $document) }}" style="margin-top:10px;display:flex;gap:6px;flex-wrap:wrap;align-items:flex-end">
                @csrf @method('put')
                <div class="field" style="margin:0"><label>Sección del KB</label><select name="section"><option value="">— No está en el KB —</option>
                    @foreach (\App\Models\LibraryDocument::SECTIONS as $k => $s)<option value="{{ $k }}" @selected($document->section === $k)>{{ $s[0] }}</option>@endforeach</select></div>
                <div class="field" style="margin:0;width:90px"><label>Orden</label><input type="number" name="sort" min="0" max="999" value="{{ $document->sort }}"></div>
                <button class="btn ghost sm" type="submit">Guardar</button>
            </form>
            <form method="post" action="{{ route('library.archive', $document) }}" style="margin-top:10px">
                @csrf @method('put')
                <input type="hidden" name="archived" value="{{ $document->status === 'archived' ? 0 : 1 }}">
                <button class="btn ghost sm" type="submit">{{ $document->status === 'archived' ? 'Publicar de nuevo' : 'Archivar' }}</button>
            </form>
            @if ($document->versions->isNotEmpty())
                <h2 style="margin-top:14px">Versiones</h2>
                <table>
                    @foreach ($document->versions as $v)
                        <tr><td>v{{ $v->version }}</td><td class="small">{{ $v->created_at?->format('d/m/Y H:i') }} · {{ $v->uploader?->username }}<div class="muted">{{ $v->notes }}</div></td>
                            <td><a class="small" href="{{ route('library.download.version', [$document, $v]) }}">Descargar</a></td></tr>
                    @endforeach
                </table>
            @endif
        </div>
    @endif
</div>

@if ($report)
    @php($done = collect($report)->whereNotNull('ack')->count())
    <div class="card">
        <h2>Constancias · {{ $done }} de {{ count($report) }} (versión {{ $document->version }})</h2>
        <table>
            <tr><th>Usuario</th><th>Estado</th></tr>
            @foreach ($report as $r)
                <tr><td>{{ $r['user']->label() }}</td>
                    <td>@if ($r['ack'])<span class="badge ok">Aceptado</span> <span class="small muted">{{ $r['ack']->acknowledged_at->format('d/m/Y H:i') }} · {{ $r['ack']->channel === 'app' ? 'app' : 'portal' }}</span>@else<span class="badge warn">Pendiente</span>@endif</td></tr>
            @endforeach
        </table>
    </div>
@endif
@endsection
