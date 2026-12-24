<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>Evaluación de candidatos · Kamsys Network</title>
    <link rel="stylesheet" href="{{ asset('css/evaluacion.css') }}?v={{ config('portalkn.version') }}">
</head>
<body>
{{-- 2.45 · Página del candidato. Nunca recibe puntajes ni la clave: solo preguntas y opciones en su orden aleatorio. --}}
<main class="wrap" id="ev" data-base="{{ url('evaluacion/'.$a->token) }}" data-status="{{ $a->status }}" data-left="{{ $a->secondsLeft() ?? '' }}">
    <header>
        <div><small>SOLUCIONES LIVEN, SRL · KAMSYS NETWORK</small><h1>EVALUACIÓN DE CANDIDATOS</h1><p>{{ $title }}</p></div>
        <span class="badge" data-timer>{{ $a->time_limit_minutes }} minutos</span>
    </header>

    @if ($a->isFinished())
        <section class="card done"><h2>Evaluación entregada</h2><p>Gracias, {{ $a->candidate->name }}. Sus respuestas fueron recibidas. La empresa se comunicará con usted.</p></section>
    @else
        <section class="card" data-intro @if ($a->status === 'started') hidden @endif>
            <h2>Hola, {{ $a->candidate->name }}</h2>
            <p>Esta evaluación tiene <b>{{ count($a->layout) }} preguntas</b>. Dispone de <b>{{ $a->time_limit_minutes }} minutos</b> desde que pulse el botón.</p>
            <ul>
                <li>Elija en cada pregunta la opción que mejor describa lo que usted haría. Hay una sola respuesta por pregunta.</li>
                <li>Cada respuesta se guarda al marcarla. Si se corta la conexión, vuelva a abrir el mismo enlace y continúe.</li>
                <li>Al terminar el tiempo, la evaluación se entrega sola con lo que haya respondido.</li>
                <li>Responda usted solo, sin ayuda ni consultas. Quedan registradas las salidas de esta página.</li>
            </ul>
            <button class="primary" type="button" data-start>Estoy listo, iniciar evaluación</button>
        </section>
        <section data-questions></section>
        <section class="card" data-finish hidden>
            <p data-progress></p>
            <button class="primary" type="button" data-submit>Entregar evaluación</button>
        </section>
    @endif
</main>
<script>window.EV_DATA = @json($data);</script>
<script src="{{ asset('js/evaluacion.js') }}?v={{ config('portalkn.version') }}" defer></script>
</body>
</html>
