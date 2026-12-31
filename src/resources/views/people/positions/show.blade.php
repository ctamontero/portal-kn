@extends('layouts.app')
@section('title', 'Perfil de puesto · '.$position->name)
@section('content')
<style>
    .pp h3{font-size:14px;margin:14px 0 6px;text-transform:uppercase;letter-spacing:.03em;color:var(--muted)}
    .pp ul{margin:0;padding-left:18px}.pp li{margin:2px 0}
    .pp .two{display:grid;grid-template-columns:1fr 1fr;gap:14px}
    .pp .lvl{letter-spacing:2px;color:var(--blue)}
    @media (max-width:700px){.pp .two{grid-template-columns:1fr}}
    @media print{.noprint,nav,aside,header{display:none!important}.card{box-shadow:none;border:0}.pp{font-size:12px}}
</style>
<div class="head noprint"><div><h1>Perfil de puesto</h1></div>
    <div style="display:flex;gap:8px">
        @if ($full)<a class="btn ghost" href="{{ route('people.positions.index') }}">Volver</a>@else<a class="btn ghost" href="{{ route('my-profile') }}">Mi ficha</a>@endif
        <button class="btn" type="button" onclick="window.print()">🖨 Imprimir / PDF</button></div></div>

<div class="card pp">
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
        <div><div class="muted small">Soluciones Liven, S.R.L. · Kamsys Network</div>
            <h2 style="margin:4px 0">{{ $position->name }}</h2>
            <div class="muted small"><span class="mono">{{ $position->code }}</span> · versión {{ $position->version }}{{ $position->area ? ' · '.$position->area : '' }}{{ $position->level ? ' · '.$position->level : '' }}</div></div>
        <div class="small" style="text-align:right">Actualizado: {{ $position->updated_at->format('d/m/Y') }}{{ $position->updater ? ' · '.$position->updater->name : '' }}</div>
    </div>

    <table class="small" style="margin-top:10px">
        <tr><th style="width:26%">Reporta a</th><td>{{ $position->reportsTo?->name ?? ($p['reports_to'] ?? '—') }}</td></tr>
        @if (! empty($p['supervises']))<tr><th>Supervisa o guía a</th><td>{{ implode(' · ', $p['supervises']) }}</td></tr>@endif
        @if (! empty($p['coordinates_with']))<tr><th>Coordina con</th><td>{{ implode(' · ', $p['coordinates_with']) }}</td></tr>@endif
        @if (! empty($p['schedule']))<tr><th>Horario</th><td>{{ $p['schedule'] }}</td></tr>@endif
    </table>

    @if (! empty($p['mission']))<h3>Misión del puesto</h3><p style="margin:0">{{ $p['mission'] }}</p>@endif

    @if (! empty($p['responsibilities']))
        <h3>Funciones principales</h3>
        <table class="small"><tr><th style="width:90px">Proc.</th><th>Función</th><th style="width:30%">Cuándo</th></tr>
            @foreach ($p['responsibilities'] as $r)<tr><td class="mono">{{ $r['code'] }}</td><td>{{ $r['name'] }}</td><td>{{ $r['when'] }}</td></tr>@endforeach
        </table>
    @endif

    <div class="two">
        <div><h3>Lo que decide</h3><ul>@foreach ($p['decides'] ?? [] as $x)<li>{{ $x }}</li>@endforeach</ul></div>
        <div><h3>Lo que no decide (escala)</h3><ul>@foreach ($p['not_decides'] ?? [] as $x)<li>{{ $x }}</li>@endforeach</ul></div>
    </div>
    <div class="two">
        <div><h3>Indicadores</h3><ul>@foreach ($p['indicators'] ?? [] as $x)<li>{{ $x }}</li>@endforeach</ul></div>
        <div><h3>Herramientas</h3><ul>@foreach ($p['tools'] ?? [] as $x)<li>{{ $x }}</li>@endforeach</ul></div>
    </div>
    @if (! empty($p['never']))<h3>Lo que nunca debe hacer</h3><ul>@foreach ($p['never'] as $x)<li>{{ $x }}</li>@endforeach</ul>@endif

    @php($req = $p['requirements'] ?? [])
    <h3>Requisitos</h3>
    <table class="small">
        @if (! empty($req['education']))<tr><th style="width:26%">Formación</th><td>{{ $req['education'] }}</td></tr>@endif
        @if (! empty($req['experience']))<tr><th>Experiencia</th><td>{{ $req['experience'] }}</td></tr>@endif
        @if (! empty($req['knowledge']))<tr><th>Conocimientos</th><td>{{ implode(' · ', $req['knowledge']) }}</td></tr>@endif
        @if (! empty($req['certifications']))<tr><th>Certificaciones</th><td>{{ implode(' · ', $req['certifications']) }}</td></tr>@endif
        @if (! empty($req['other']))<tr><th>Otros</th><td>{{ implode(' · ', $req['other']) }}</td></tr>@endif
    </table>
    @if (! empty($p['requirements_note']))<p class="muted small" style="margin:4px 0">{{ $p['requirements_note'] }}</p>@endif

    @if (! empty($p['competencies']))
        <h3>Competencias y nivel esperado (1 a 5)</h3>
        <table class="small"><tr><th>Competencia</th><th style="width:90px">Nivel</th><th>Qué se espera</th></tr>
            @foreach ($p['competencies'] as $c)<tr><td>{{ $c['name'] }}</td><td class="lvl" title="{{ $c['level'] }} de 5">{{ str_repeat('●', $c['level']) }}{{ str_repeat('○', 5 - $c['level']) }}</td><td>{{ $c['description'] }}</td></tr>@endforeach
        </table>
    @endif

    @if (! empty($p['style']))
        <h3>Estilo de trabajo esperado (DISC)</h3>
        @include('people.positions._style', ['ideal' => $p['style']['ideal']])
        @if (! empty($p['style']['why']))<p class="small" style="margin:4px 0">{{ $p['style']['why'] }}</p>@endif
        <p class="muted small" style="margin:2px 0">Orientación: cualquier estilo puede desempeñar bien el puesto con el acompañamiento adecuado. No se usa para decidir contrataciones.</p>
    @endif

    <div class="two">
        @if (! empty($p['growth']))<div><h3>Crecimiento</h3><p class="small" style="margin:0">{{ $p['growth'] }}</p></div>@endif
        @if (! empty($p['probation']))<div><h3>Período de prueba</h3><p class="small" style="margin:0">{{ $p['probation'] }}</p></div>@endif
    </div>

    @if ($position->tests->isNotEmpty() && auth()->user()->hasPermission('recruitment.manage'))
        <h3 class="noprint">Prueba de selección</h3>
        <p class="small noprint" style="margin:0">@foreach ($position->tests as $t)<b>{{ $t->name }}</b> <span class="mono muted">{{ $t->code }}</span>@if (! $loop->last) · @endif @endforeach</p>
    @endif
</div>

@if ($rec)
    @include('people.positions._recruitment')
@endif

@if ($full && auth()->user()->hasPermission('positions.manage'))
<div class="card noprint">
    <h2 style="margin-top:0">Perfil de reclutamiento</h2>
    <form method="post" action="{{ route('people.positions.recruitment', $position) }}" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">
        @csrf
        <div class="field" style="flex:1;min-width:260px;margin:0"><label>{{ $rec ? 'Reemplazar' : 'Cargar' }} el perfil de reclutamiento (archivo JSON «kn-job-recruitment»)</label>
            <input type="file" name="file" accept=".json,application/json" required>
            <label class="check small"><input type="checkbox" name="other_code" value="1"> El archivo indica otro código de puesto; cargarlo aquí de todos modos</label>
            <div class="muted small">Anuncio, requisitos del candidato, beneficios, condiciones, proceso de selección, reglas del curso previo, preguntas de entrevista y notas internas.
                Al recargar el archivo de perfiles de puesto, el reclutamiento se conserva.</div></div>
        <button class="btn" type="submit">⬆ Cargar</button>
    </form>
    @if ($rec)
        <form method="post" action="{{ route('people.positions.recruitment.remove', $position) }}" style="margin-top:8px" onsubmit="return confirm('¿Quitar el perfil de reclutamiento de este puesto?')">
            @csrf @method('delete')<button class="btn ghost sm" type="submit">Quitar el perfil de reclutamiento</button></form>
    @endif
</div>
@endif

@if ($full && $employees->isNotEmpty())
<div class="card noprint">
    <h2>Empleados en este puesto ({{ $employees->count() }})</h2>
    <table class="small">
        <tr><th>Empleado</th><th>Ingreso</th>@can('employees.work_profile')<th>Estilo de trabajo</th><th>Compatibilidad con el puesto</th>@endcan</tr>
        @foreach ($employees as $e)
            <tr><td><a href="{{ route('people.employees.show', $e) }}">{{ $e->fullName() }}</a> <span class="mono muted">{{ $e->code }}</span></td>
                <td>{{ $e->hire_date?->format('d/m/Y') ?? '—' }}</td>
                @can('employees.work_profile')
                    <td>{{ $e->kn_profile?->label ?? '—' }}@if ($e->kn_profile) <span class="muted">({{ \App\Models\WorkProfile::VERIFICATION[$e->kn_profile->verification] }})</span>@endif</td>
                    <td>@include('people.positions._fit', ['fit' => $e->kn_fit])@unless ($e->kn_fit) — @endunless</td>
                @endcan</tr>
        @endforeach
    </table>
</div>
@endif
@endsection
