@extends('layouts.app')
@section('title', $c->title)
@section('content')
<link rel="stylesheet" href="{{ asset('css/induccion.css') }}?v={{ config('portalkn.version') }}">
@php($p = $e->progress ?? [])
@php($lessons = $c->lessons())
@php($seen = collect($lessons)->filter(fn ($l) => ! empty($p['lessons'][$l['id']]['viewed_at']))->count())
@php($quizzes = collect($lessons)->filter(fn ($l) => ! empty($l['quiz'])))
@php($passed = $quizzes->filter(fn ($l) => ! empty($p['lessons'][$l['id']]['passed']))->count())
<div class="head"><div><div class="ind-kind">{{ $c->kind === 'general' ? 'Inducción general' : 'Inducción del puesto'.($c->position ? ' · '.$c->position->name : '') }}</div>
    <h1 style="margin:2px 0">{{ $c->title }}</h1>
    @unless ($own)<p class="muted">Avance de <b>{{ $e->employee->fullName() }}</b> (solo lectura).</p>@endunless
    @if ($c->definition['description'])<p class="muted">{{ $c->definition['description'] }}</p>@endif</div>
    <div>@if ($own)<a class="btn ghost" href="{{ route('training.index') }}">Mis cursos</a>@else<a class="btn ghost" href="{{ route('training.admin') }}">Gestión</a>@endif</div></div>

<div class="card">
    <div style="display:flex;justify-content:space-between;align-items:baseline;flex-wrap:wrap;gap:8px">
        <div><span class="muted small">Nivel alcanzado</span><div class="ind-level">{{ $e->level }} · {{ $e->score }}/100</div></div>
        <span class="badge {{ $e->status === 'aprobado' ? 'ok' : ($e->status === 'en_curso' ? 'warn' : 'off') }}">{{ \App\Models\Training\Enrollment::STATUS[$e->status] }}{{ $e->completed_at ? ' el '.$e->completed_at->format('d/m/Y') : '' }}</span>
    </div>
    @include('training._meter', ['course' => $c, 'score' => $e->score])
    <p class="small muted" style="margin:8px 0 0">Lecciones vistas: <b>{{ $seen }}/{{ count($lessons) }}</b> · quiz aprobados: <b>{{ $passed }}/{{ $quizzes->count() }}</b>
        @if ($c->hasFinal()) · examen final: <b>{{ isset($p['final']['best']) ? $p['final']['best'].' %' : 'pendiente' }}</b>@endif
        · nota mínima {{ $c->definition['pass_mark'] }} %. El nivel suma lo visto, el mejor resultado de cada quiz{{ $c->hasFinal() ? ' y el examen final' : '' }}.</p>
    @if ($own && $next)<p style="margin:12px 0 0"><a class="btn" href="{{ route('training.lesson', [$e, $next['id']]) }}">▶ Continuar: {{ $next['title'] }}</a></p>@endif
</div>

@foreach ($c->definition['modules'] as $mi => $m)
<div class="card ind-mod">
    <h3>Módulo {{ $mi + 1 }} · {{ $m['title'] }}</h3>
    @if ($m['summary'])<p class="muted small" style="margin:0 0 8px">{{ $m['summary'] }}</p>@endif
    @if (! empty($m['video']))
        <details class="ind-secvid" @if ($mi === 0 && $e->status === 'asignado') open @endif><summary>🎬 Video de la sección{{ $m['video']['duration'] ? ' · '.intdiv($m['video']['duration'], 60).':'.str_pad($m['video']['duration'] % 60, 2, '0', STR_PAD_LEFT).' min' : '' }}{{ $m['video']['caption'] ? ' · '.$m['video']['caption'] : '' }}</summary>
            <video controls preload="none" playsinline @if ($m['video']['poster']) poster="{{ route('training.media', [$c, $m['video']['poster']]) }}" @endif><source src="{{ route('training.media', [$c, $m['video']['src']]) }}" type="video/mp4"></video></details>
    @endif
    <ul class="ind-lessons">
        @foreach ($m['lessons'] as $l)
            @php($s = $p['lessons'][$l['id']] ?? [])
            @php($ok = ! empty($s['viewed_at']) && (empty($l['quiz']) || ! empty($s['passed'])))
            <li><span @class(['st', 'ok' => $ok, 'half' => ! $ok && (! empty($s['viewed_at']) || isset($s['best']))])>{{ $ok ? '✓' : $loop->iteration }}</span>
                <span class="t"><a href="{{ route('training.lesson', [$e, $l['id']]) }}">{{ $l['title'] }}</a>
                    <div class="m">{{ $l['minutes'] }} min @if (! empty($l['quiz'])) · quiz de {{ count($l['quiz']) }} @endif
                        @if (isset($s['best'])) · mejor {{ $s['best'] }} % ({{ $s['attempts'] }} {{ $s['attempts'] == 1 ? 'intento' : 'intentos' }})@endif</div></span>
            </li>
        @endforeach
    </ul>
</div>
@endforeach

@if ($c->hasFinal())
<div class="card">
    <h2>Examen final</h2>
    <p class="muted small">{{ $c->definition['final_exam']['count'] }} preguntas tomadas al azar del banco del curso. Se aprueba con {{ $c->definition['pass_mark'] }} % o más y sin fallar ninguna pregunta clave (⚠).</p>
    @if ($own)
        @if ($seen < count($lessons))<p class="small">Se habilita cuando veas todas las lecciones.</p>
        @else<form method="post" action="{{ route('training.quiz', [$e, 'final']) }}">@csrf<button class="btn" type="submit">{{ isset($p['final']) ? 'Repetir el examen final' : 'Hacer el examen final' }}</button></form>@endif
    @endif
</div>
@endif
@endsection
