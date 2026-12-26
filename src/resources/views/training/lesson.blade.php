@extends('layouts.app')
@section('title', $l['title'])
@section('content')
<link rel="stylesheet" href="{{ asset('css/induccion.css') }}?v={{ config('portalkn.version') }}">
@php($all = $c->lessons())
@php($idx = collect($all)->search(fn ($x) => $x['id'] === $l['id']))
@php($prev = $all[$idx - 1] ?? null)
@php($nextL = $all[$idx + 1] ?? null)
@php($go = fn ($x) => $preview ? route('training.preview', [$c, $x['id']]) : route('training.lesson', [$e, $x['id']]))
<div class="head"><div>
    <div class="ind-kind">{{ $c->title }} · {{ $l['module'] }}</div>
    <h1 style="margin:2px 0">{{ $l['title'] }}</h1>
    <p class="muted small" style="margin:0">Lección {{ $idx + 1 }} de {{ count($all) }} · {{ $l['minutes'] }} min @if (! empty($l['quiz'])) · quiz de {{ count($l['quiz']) }} preguntas @endif
        @if (isset($state['best'])) · tu mejor resultado: <b>{{ $state['best'] }} %</b>@endif</p></div>
    <div>@if ($preview)<span class="badge warn">Vista previa</span> <a class="btn ghost" href="{{ route('training.admin') }}">Gestión</a>@else<a class="btn ghost" href="{{ route('training.course', $e) }}">Índice del curso</a>@endif</div></div>

<div class="card ind-lesson">
    @if ($l['summary'])<div class="ind-callout info" style="margin-bottom:18px"><b>En esta lección</b><p>{{ $l['summary'] }}</p></div>@endif
    @include('training._blocks')

    @if ($own)
        <form method="post" action="{{ route('training.viewed', [$e, $l['id']]) }}" style="margin-top:10px">@csrf
            <button class="btn" type="submit">{{ empty($l['quiz']) ? '✓ Terminé la lección' : '✓ Terminé la lección · hacer el quiz' }}</button>
            @if (! empty($state['passed']))<span class="badge ok">Quiz aprobado</span>@endif
        </form>
    @endif
    <div class="ind-nav">
        <span>@if ($prev)<a class="btn ghost sm" href="{{ $go($prev) }}">← {{ $prev['title'] }}</a>@endif</span>
        <span>@if ($nextL)<a class="btn ghost sm" href="{{ $go($nextL) }}">{{ $nextL['title'] }} →</a>@endif</span>
    </div>
</div>
@endsection
