@extends('layouts.app')
@section('title', 'Inducción · gestión')
@section('content')
<link rel="stylesheet" href="{{ asset('css/induccion.css') }}?v={{ config('portalkn.version') }}">
<div class="head"><div><h1>Inducción</h1>
    <p class="muted">Cursos de inducción general y por puesto, el avance y el nivel de cada persona (automarcador) y la evaluación práctica en campo.</p></div></div>

<div class="card">
    <h2>Cursos</h2>
    @if ($courses->isEmpty())<p class="muted">Todavía no hay cursos. Cargue el paquete de cada curso.</p>@else
    <table class="small">
        <tr><th>Curso</th><th>Tipo</th><th>Lecciones</th><th style="text-align:right">Inscritos</th><th></th></tr>
        @foreach ($courses as $c)
            <tr @class(['off' => ! $c->is_active])>
                <td><b>{{ $c->title }}</b><div class="muted mono">{{ $c->code }} · v{{ $c->version }}@unless ($c->is_active) · <b>desactivado</b>@endunless</div></td>
                <td>{{ $c->kind === 'general' ? 'General' : 'Puesto: '.($c->position?->name ?? ($c->definition['position'] ?? '—')) }}</td>
                <td>{{ count($c->lessons()) }}{{ $c->hasFinal() ? ' + examen' : '' }}{{ ! empty($c->definition['field_evaluation']) ? ' + campo' : '' }}</td>
                <td style="text-align:right">{{ $c->enrollments_count }}</td>
                <td style="white-space:nowrap"><a class="btn ghost sm" href="{{ route('training.preview', $c) }}">Vista previa</a>
                    @if (! empty($c->definition['field_evaluation']))<a class="btn ghost sm" href="{{ route('training.field.blank', $c) }}">Plantilla de campo</a>@endif
                    @if ($canManage)<form method="post" action="{{ route('training.toggle', $c) }}" style="display:inline">@csrf<button class="btn ghost sm" type="submit">{{ $c->is_active ? 'Desactivar' : 'Activar' }}</button></form>@endif</td>
            </tr>
        @endforeach
    </table>@endif
    @if ($canManage)
        <form method="post" action="{{ route('training.import') }}" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end;margin-top:12px">@csrf
            <div class="field" style="flex:1;min-width:260px;margin:0"><label>Cargar curso (paquete .zip con course.json y media/)</label><input type="file" name="file" accept=".zip" required>
                <div class="muted small">Una versión nueva del mismo curso desactiva la anterior; quien ya la tenía la termina igual.</div></div>
            <button class="btn" type="submit">⬆ Cargar curso</button></form>
    @endif
</div>

@if ($canManage)
<form class="card" method="post" action="{{ route('training.assign') }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end">@csrf
    <div class="field" style="margin:0;min-width:240px"><label>Empleado</label><select name="employee_id" required><option value="">—</option>@foreach ($employees as $emp)<option value="{{ $emp->id }}">{{ $emp->fullName() }} ({{ $emp->code }})</option>@endforeach</select></div>
    <div class="field" style="margin:0;min-width:240px"><label>Curso</label><select name="course_id"><option value="">Inducción general + la de su puesto</option>@foreach ($courses->where('is_active', true) as $c)<option value="{{ $c->id }}">{{ $c->title }}</option>@endforeach</select></div>
    <button class="btn" type="submit">Asignar</button>
</form>
@endif

<div class="card">
    <h2>Avance del personal</h2>
    <form method="get" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:10px">
        <select name="curso"><option value="">Todos los cursos</option>@foreach ($courses as $c)<option value="{{ $c->id }}" @selected(request('curso') == $c->id)>{{ $c->title }} v{{ $c->version }}</option>@endforeach</select>
        <select name="estado"><option value="">Todos los estados</option>@foreach (\App\Models\Training\Enrollment::STATUS as $k => $v)<option value="{{ $k }}" @selected(request('estado') === $k)>{{ $v }}</option>@endforeach</select>
        <button class="btn ghost sm" type="submit">Filtrar</button></form>
    @if ($enrollments->isEmpty())<p class="muted">Nadie tiene cursos asignados todavía.</p>@else
    <table class="small">
        <tr><th>Empleado</th><th>Curso</th><th>Estado</th><th style="width:28%">Nivel</th><th>Actualizado</th></tr>
        @foreach ($enrollments as $en)
            <tr><td><a href="{{ route('people.employees.show', $en->employee) }}">{{ $en->employee->fullName() }}</a></td>
                <td><a href="{{ route('training.course', $en) }}">{{ $en->course->title }}</a></td>
                <td><span class="badge {{ $en->status === 'aprobado' ? 'ok' : ($en->status === 'en_curso' ? 'warn' : 'off') }}">{{ \App\Models\Training\Enrollment::STATUS[$en->status] }}</span></td>
                <td><b>{{ $en->level }}</b> · {{ $en->score }}/100<div class="ind-meter" style="height:6px;margin-top:3px"><span style="width:{{ max(2, $en->score) }}%"></span></div></td>
                <td>{{ $en->updated_at->format('d/m/Y H:i') }}</td></tr>
        @endforeach
    </table>@endif
</div>

<div class="card">
    <h2>Evaluación práctica en campo</h2>
    @can('training.evaluate')
        @php($fieldCourses = $courses->filter(fn ($c) => ! empty($c->definition['field_evaluation'])))
        @if ($fieldCourses->isNotEmpty())
        <form method="post" action="{{ route('training.field.create') }}" style="display:flex;gap:8px;flex-wrap:wrap;align-items:end;margin-bottom:12px">@csrf
            <div class="field" style="margin:0;min-width:240px"><label>Empleado</label><select name="employee_id" required><option value="">—</option>@foreach ($employees as $emp)<option value="{{ $emp->id }}">{{ $emp->fullName() }}</option>@endforeach</select></div>
            <div class="field" style="margin:0;min-width:240px"><label>Plantilla</label><select name="course_id" required>@foreach ($fieldCourses as $c)<option value="{{ $c->id }}">{{ $c->definition['field_evaluation']['title'] }} · {{ $c->title }}</option>@endforeach</select></div>
            <button class="btn" type="submit">Nueva evaluación</button></form>
        @endif
    @endcan
    @if ($evaluations->isEmpty())<p class="muted small">Sin evaluaciones todavía.</p>@else
    <table class="small"><tr><th>Empleado</th><th>Plantilla</th><th>Fecha</th><th>Resultado</th><th>Evaluador</th></tr>
        @foreach ($evaluations as $ev)
            <tr><td>{{ $ev->employee->fullName() }}</td><td><a href="{{ route('training.field.edit', $ev) }}">{{ $ev->template['title'] }}</a></td><td>{{ $ev->held_on?->format('d/m/Y') }}</td>
                <td>@if ($ev->isFinal())<span class="badge {{ $ev->decision === 'apto' ? 'ok' : ($ev->decision === 'observaciones' ? 'warn' : 'bad') }}">{{ \App\Models\Training\FieldEvaluation::DECISIONS[$ev->decision] }} · {{ $ev->score }} %</span>@else<span class="badge off">Borrador</span>@endif</td>
                <td>{{ $ev->evaluator?->name }}</td></tr>
        @endforeach</table>@endif
</div>
@endsection
