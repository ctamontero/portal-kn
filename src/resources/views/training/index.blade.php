@extends('layouts.app')
@section('title', 'Mi inducción')

@section('content')
<link rel="stylesheet" href="{{ asset('css/induccion.css') }}?v={{ config('portalkn.version') }}">
<div class="head"><div><h1>Mi inducción</h1>
    <p class="muted">Primero la inducción general de la empresa y luego la de tu puesto. Cada lección tiene videos, simulaciones y un quiz corto;
        el marcador sube con lo que ves y con lo que respondes bien. Puedes repetir los quiz cuantas veces quieras.</p></div></div>
@if ($enrollments->isEmpty())
    <div class="alert warn">Todavía no tienes cursos asignados. Recursos humanos te los asigna al ingresar.</div>
@else
<div class="ind-cards">
    @foreach ($enrollments as $e)
        @php($c = $e->course)
        @php($total = count($c->lessons()))
        @php($seen = collect($e->progress['lessons'] ?? [])->filter(fn ($s) => ! empty($s['viewed_at']))->count())
        <div class="ind-card">
            <div class="ind-kind">{{ $c->kind === 'general' ? 'Inducción general' : 'Inducción del puesto' }}</div>
            <h3>{{ $c->title }}</h3>
            <div style="display:flex;justify-content:space-between;align-items:baseline"><span class="ind-level">{{ $e->level }}</span>
                <span class="badge {{ $e->status === 'aprobado' ? 'ok' : ($e->status === 'en_curso' ? 'warn' : 'off') }}">{{ \App\Models\Training\Enrollment::STATUS[$e->status] }}</span></div>
            @include('training._meter', ['course' => $c, 'score' => $e->score])
            <div class="small muted">{{ $seen }} de {{ $total }} lecciones · nivel {{ $e->score }} de 100</div>
            <a class="btn" href="{{ route('training.course', $e) }}">{{ $e->status === 'asignado' ? 'Empezar' : ($e->status === 'aprobado' ? 'Repasar' : 'Continuar') }}</a>
        </div>
    @endforeach
</div>
@endif
@endsection
