@extends('layouts.app')
@section('title', 'Perfiles de puesto')
@section('content')
<div class="head"><div><h1>Perfiles de puesto</h1>
    <p class="muted">El modelo de cada posición: misión, a quién reporta, funciones, lo que decide y lo que no, indicadores, requisitos,
        competencias y el estilo de trabajo esperado. Se enlaza con la ficha de cada empleado y con la prueba de selección del puesto.</p></div></div>

@if ($positions->isNotEmpty())
<div class="card">
    <table class="small">
        <tr><th>Puesto</th><th>Área</th><th>Reporta a</th><th>Estilo esperado</th><th style="text-align:right">Empleados</th><th>Prueba</th><th>Reclutamiento</th><th></th></tr>
        @foreach ($positions as $pos)
            @php($st = $pos->definition['style'] ?? null)
            <tr @class(['off' => ! $pos->is_active])>
                <td><a href="{{ route('people.positions.show', $pos) }}"><b>{{ $pos->name }}</b></a><div class="muted mono">{{ $pos->code }} · v{{ $pos->version }}@unless ($pos->is_active) · <b>desactivado</b>@endunless</div></td>
                <td>{{ $pos->area ?? '—' }}<div class="muted">{{ $pos->level }}</div></td>
                <td>{{ $pos->reportsTo?->name ?? ($pos->definition['reports_to'] ?? '—') }}</td>
                <td>@if ($st)<b>{{ $st['primary'] }}</b>{{ $st['secondary'] ? ' / '.$st['secondary'] : '' }}@else — @endif</td>
                <td style="text-align:right">{{ $pos->employees_count }}</td>
                <td>{{ $pos->tests_count ? '✓' : '—' }}</td>
                <td>@if (! empty($pos->definition['recruitment']))<a href="{{ route('people.positions.ad', $pos) }}">📣 anuncio</a>@if (\App\Domain\People\JobPositions::placeholders($pos->definition['recruitment'])) <span class="muted" title="Hay datos por completar">· por completar</span>@endif @else — @endif</td>
                <td>@can('positions.manage')<form method="post" action="{{ route('people.positions.toggle', $pos) }}">@csrf<button class="btn ghost sm" type="submit">{{ $pos->is_active ? 'Desactivar' : 'Activar' }}</button></form>@endcan</td>
            </tr>
        @endforeach
    </table>
    <p class="muted small" style="margin:8px 0 0">Estilo esperado según el modelo DISC: D Dominante · Resolutivo, I Influyente · Comunicador, S Estable · Servicial, C Concienzudo · Metódico.
        Es una orientación para ubicar y acompañar a las personas; no decide contrataciones.</p>
</div>
@else
    <div class="alert warn">Todavía no hay perfiles de puesto. Cargue el archivo de perfiles de la empresa.</div>
@endif

@can('positions.manage')
<form class="card" method="post" action="{{ route('people.positions.import') }}" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
    @csrf
    <div class="field" style="flex:1;min-width:260px;margin:0"><label>Cargar o actualizar perfiles (archivo JSON)</label><input type="file" name="file" accept=".json,application/json" required>
        <div class="muted small">Si un puesto ya existe (mismo código) se actualiza. Se enlaza solo con su prueba de selección si ya está en el banco. También acepta un perfil de reclutamiento («kn-job-recruitment») con el código de su puesto.</div></div>
    <button class="btn" type="submit">⬆ Cargar perfiles</button>
</form>
@endcan
@endsection
