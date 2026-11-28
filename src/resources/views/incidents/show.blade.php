@extends('layouts.app')
@section('title', $report->code())
@section('content')
<div class="head">
    <div><h1>{{ $report->code() }} · {{ $report->title }}</h1>
        <p class="muted"><a href="{{ request()->query('mio') || ! $canManage ? route('incidents.mine') : route('incidents.index') }}">← Volver</a></p></div>
    <div><span @class(['badge', 'bad' => $report->type === 'accidente', 'warn' => $report->type === 'personal'])>{{ $report->typeLabel() }}</span>
        <span class="badge {{ $report->badge() }}">{{ $report->statusLabel() }}</span></div>
</div>
<div class="grid g2">
    <div class="card">
        <table>
            <tr><th style="width:36%">Reportado por</th><td>{{ $report->employee?->fullName() ?? $report->user->label() }}</td></tr>
            <tr><th>Ocurrió</th><td>{{ $report->occurred_at->format('d/m/Y H:i') }}</td></tr>
            <tr><th>Enviado</th><td>{{ $report->created_at->format('d/m/Y H:i') }}</td></tr>
            @if ($canManage && $report->mapsUrl())<tr><th>Ubicación</th><td><a href="{{ $report->mapsUrl() }}" target="_blank" rel="noopener">📍 Ver en el mapa</a>@if ($report->gps_accuracy) <span class="muted small">±{{ $report->gps_accuracy }} m</span>@endif</td></tr>@endif
            @if ($report->closed_at)<tr><th>Cerrado</th><td>{{ $report->closed_at->format('d/m/Y H:i') }}</td></tr>@endif
        </table>
        <p style="white-space:pre-line;margin-bottom:0">{{ $report->description }}</p>
    </div>
    <div class="card">
        <h2>Archivos ({{ $report->files->count() }})</h2>
        @forelse ($report->files as $f)
            @php($url = route('incidents.file', [$report, $f]))
            <div style="display:flex;gap:10px;align-items:center;margin-bottom:10px">
                @if ($f->kind === 'photo')<a href="{{ $url }}" target="_blank"><img src="{{ $url }}" alt="" style="width:72px;height:72px;object-fit:cover;border-radius:8px;border:1px solid var(--line)"></a>
                @elseif ($f->kind === 'video')<video src="{{ $url }}" controls preload="metadata" style="width:180px;border-radius:8px"></video>
                @else<span class="badge">📄</span>@endif
                <div class="small"><a href="{{ $url }}?descargar=1">{{ $f->original_name }}</a><div class="muted">{{ $f->kindLabel() }} · {{ $f->humanSize() }} · {{ $f->created_at->format('d/m H:i') }}</div></div>
            </div>
        @empty
            <p class="muted">Sin archivos.</p>
        @endforelse
    </div>
</div>
<div class="grid g2">
    <div class="card">
        <h2>Historia</h2>
        <ul class="timeline">
            @foreach ($report->events as $e)
                <li><b>{{ $e->label() }}</b>@if ($e->to_status && $e->type === 'status_changed') → {{ \App\Models\IncidentReport::STATUSES[$e->to_status] ?? $e->to_status }}@endif
                    <div class="muted small">{{ $e->user?->label() ?? 'sistema' }} · {{ $e->created_at->format('d/m/Y H:i') }}</div>
                    @if ($e->comment)<div style="white-space:pre-line">{{ $e->comment }}</div>@endif
                    @if (! empty($e->details['files']))<div class="muted small">📎 {{ implode(', ', $e->details['files']) }}</div>@endif
                </li>
            @endforeach
        </ul>
    </div>
    <div>
        @if (! $report->isClosed())
            <div class="card">
                <h2>Agregar comentario o archivos</h2>
                <form method="post" action="{{ route('incidents.comment', $report) }}" enctype="multipart/form-data">
                    @csrf
                    <div class="field"><textarea name="comment" rows="3" maxlength="2000">{{ old('comment') }}</textarea></div>
                    @include('incidents._files_input')
                    <button class="btn" type="submit">Agregar</button>
                </form>
            </div>
        @endif
        @if ($canManage)
            <div class="card">
                <h2>Atender</h2>
                <form method="post" action="{{ route('incidents.status', $report) }}">
                    @csrf @method('put')
                    <div class="field"><label for="status">Estado</label><select id="status" name="status">
                        @foreach (\App\Models\IncidentReport::STATUSES as $k => $v)<option value="{{ $k }}" @selected($report->status === $k)>{{ $v }}</option>@endforeach</select></div>
                    <div class="field"><label for="note">Nota (obligatoria para cerrar: qué se hizo)</label><textarea id="note" name="note" rows="2" maxlength="2000"></textarea></div>
                    <button class="btn" type="submit">Guardar estado</button>
                </form>
            </div>
        @endif
    </div>
</div>
@endsection
