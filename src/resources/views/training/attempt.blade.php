@extends('layouts.app')
@section('title', 'Quiz · '.($lesson['title'] ?? 'Examen final'))
@section('content')
<link rel="stylesheet" href="{{ asset('css/induccion.css') }}?v={{ config('portalkn.version') }}">
@php($done = $a->submitted_at !== null)
<div class="head"><div><div class="ind-kind">{{ $c->title }}</div>
    <h1 style="margin:2px 0">{{ $lesson ? 'Quiz · '.$lesson['title'] : 'Examen final' }}</h1>
    <p class="muted small" style="margin:0">{{ count($questions) }} preguntas · nota mínima {{ $c->definition['pass_mark'] }} % · las marcadas con ⚠ son preguntas clave: fallarlas impide aprobar.</p></div>
    <div><a class="btn ghost" href="{{ route('training.course', $e) }}">Índice del curso</a></div></div>

@if ($done)
    <div class="alert {{ $a->passed ? 'ok' : 'bad' }}"><b>{{ $a->score }} %</b> ·
        {{ $a->passed ? '¡Aprobado!' : ($a->critical_fail ? 'No aprobado: fallaste una pregunta clave. Repasa la explicación y vuelve a intentarlo.' : 'No aprobado todavía. Repasa las explicaciones y vuelve a intentarlo.') }}
        · Tu nivel en el curso: <b>{{ $e->fresh()->level }} ({{ $e->fresh()->score }}/100)</b></div>
@endif

<form method="post" action="{{ route('training.submit', $a) }}" class="ind-lesson">@csrf
    @foreach ($questions as $n => $q)
        @php($order = $a->questions[$n]['order'])
        @php($right = array_search($bank[$q['id']]['answer'], $order, true))
        @php($picked = $done && ($a->answers[$q['id']]['picked'] ?? null) !== null ? array_search($a->answers[$q['id']]['picked'], $order, true) : null)
        <div class="ind-q">
            <b>{{ $n + 1 }}. {{ $q['text'] }}</b> @if ($q['critical'])<span class="badge bad" title="Pregunta clave">⚠ clave</span>@endif
            <div class="opts">
                @foreach ($q['options'] as $i => $opt)
                    <label @class(['right' => $done && $i === $right, 'wrong' => $done && $i === $picked && $i !== $right])>
                        <input type="radio" name="answer[{{ $q['id'] }}]" value="{{ $i }}" @disabled($done || ! $own) @checked($done && $i === $picked) required> <span>{{ $opt }}</span></label>
                @endforeach
            </div>
            @if ($done && $bank[$q['id']]['explain'])<div class="exp">{{ $picked === $right ? '✔' : '✘' }} {{ $bank[$q['id']]['explain'] }}</div>@endif
        </div>
    @endforeach
    @if ($own && ! $done)<button class="btn" type="submit">Entregar respuestas</button>@endif
</form>
@if ($own && $done)
    <div class="ind-nav">
        <form method="post" action="{{ route('training.quiz', [$e, $a->scope]) }}">@csrf<button class="btn ghost" type="submit">↻ Intentar de nuevo (otro orden)</button></form>
        @php($nx = \App\Domain\Training\Progress::next($e->fresh()))
        @if ($nx)<a class="btn" href="{{ route('training.lesson', [$e, $nx['id']]) }}">Siguiente: {{ $nx['title'] }} →</a>@else<a class="btn" href="{{ route('training.course', $e) }}">Ver mi avance →</a>@endif
    </div>
@endif
@endsection
