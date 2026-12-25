@extends('layouts.app')
@section('title', 'Banco de preguntas')
@section('content')
<div class="head"><div><h1>Banco de preguntas</h1>
    <p class="muted">Cada prueba tiene versiones. Para cambiar preguntas, respuestas o puntajes se crea un borrador, se edita y se publica.
        Las evaluaciones ya hechas conservan la versión con que se calificaron.</p></div>
    <a class="btn ghost" href="{{ route('recruitment.index') }}">Volver a Selección</a></div>

@foreach ($tests as $t)
    <div class="card">
        <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
            <div><h2 style="margin:0">{{ $t->name }}</h2><div class="muted small">{{ $t->code }} @unless ($t->is_active) · <b>desactivada</b>@endunless
                @if ($t->position) · puesto: <b>{{ $t->position->name }}</b>@endif</div>
                @if ($positions->isNotEmpty() && auth()->user()->hasPermission('positions.manage'))
                    <form method="post" action="{{ route('recruitment.bank.position', $t) }}" style="display:flex;gap:6px;margin-top:4px">@csrf @method('PUT')
                        <select name="job_position_id" class="small"><option value="">— Puesto de la prueba —</option>@foreach ($positions as $o)<option value="{{ $o->id }}" @selected($o->id === $t->job_position_id)>{{ $o->name }}</option>@endforeach</select>
                        <button class="btn ghost sm" type="submit">Enlazar</button></form>
                @endif</div>
            <div style="display:flex;gap:6px;flex-wrap:wrap">
                <form method="post" action="{{ route('recruitment.bank.draft', $t) }}">@csrf<button class="btn" type="submit">{{ $t->versions->contains('status', 'draft') ? 'Seguir editando el borrador' : '✏ Nueva versión (borrador)' }}</button></form>
                <form method="post" action="{{ route('recruitment.bank.toggle', $t) }}">@csrf<button class="btn ghost" type="submit">{{ $t->is_active ? 'Desactivar' : 'Activar' }}</button></form>
            </div>
        </div>
        <table class="small" style="margin-top:10px">
            <tr><th>Versión</th><th>Estado</th><th>Preguntas</th><th>Publicada</th><th>Huella</th><th></th></tr>
            @foreach ($t->versions as $v)
                <tr><td><b>v{{ $v->version }}</b></td>
                    <td><span class="badge {{ $v->status === 'published' ? 'ok' : ($v->status === 'draft' ? 'warn' : 'off') }}">{{ \App\Models\Recruitment\TestVersion::STATUSES[$v->status] }}</span></td>
                    <td>{{ count($v->definition['items'] ?? []) }}</td>
                    <td>{{ $v->published_at?->format('d/m/Y') ?? '—' }}</td>
                    <td class="mono" title="{{ $v->sha256 }}">{{ $v->sha256 ? substr($v->sha256, 0, 12).'…' : '—' }}</td>
                    <td><a class="btn ghost sm" href="{{ route('recruitment.bank.version', $v) }}">{{ $v->status === 'draft' ? 'Editar' : 'Ver' }}</a></td></tr>
            @endforeach
        </table>
    </div>
@endforeach

<form class="card" method="post" action="{{ route('recruitment.bank.import-test') }}" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
    @csrf
    <div class="field" style="flex:1;min-width:260px;margin:0"><label>Importar una prueba completa (archivo JSON)</label><input type="file" name="file" accept=".json,application/json" required>
        <div class="muted small">Las preguntas y la clave no vienen en el código del portal: se cargan aquí. Queda como borrador para revisarla y publicarla.</div></div>
    <button class="btn" type="submit">⬆ Importar prueba</button>
</form>

@if ($tests->isEmpty())<div class="alert warn">Todavía no hay pruebas. Importe el archivo de la evaluación de Kamsys o cree una prueba nueva.</div>@endif

<form class="card" method="post" action="{{ route('recruitment.bank.test') }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
    @csrf
    <div class="field" style="margin:0"><label>Código de la prueba nueva</label><input name="code" maxlength="40" required placeholder="SLKN-SECRE01"></div>
    <div class="field" style="flex:1;min-width:240px;margin:0"><label>Nombre</label><input name="name" maxlength="200" required placeholder="Evaluación para Secretaria"></div>
    <button class="btn ghost" type="submit">＋ Crear prueba</button>
</form>
@endsection
