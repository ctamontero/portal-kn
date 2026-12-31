@extends('layouts.app')
@section('title', 'Encuestas · '.$employee->fullName())
@section('content')
@php($Q = \App\Models\OrderSurvey::QUESTIONS)
<div class="head"><div><h1>Encuestas de satisfacción</h1>
    <p class="muted">{{ $employee->fullName() }} · {{ ucfirst($month->translatedFormat('F Y')) }}</p></div>
    <div style="display:flex;gap:8px;align-items:center">@include('attendance._month_nav')
        <a class="btn ghost" href="{{ route('performance', ['mes' => $month->format('Y-m')]) }}">Volver a Desempeño</a></div></div>

<div class="card" style="display:flex;gap:28px;flex-wrap:wrap">
    <div><div class="muted small">Satisfacción del mes</div><div style="font-size:26px;font-weight:700">{{ $k['satisfaction_pct'] === null ? '—' : $k['satisfaction_pct'].' %' }}</div>
        <div class="muted small">{{ $k['satisfaction'] === null ? 'sin encuestas' : \App\Models\OrderSurvey::fmt($k['satisfaction']).' de 5' }}</div></div>
    <div><div class="muted small">Encuestas</div><div style="font-size:26px;font-weight:700">{{ $k['surveys'] }}</div>
        <div class="muted small">de {{ $k['orders_completed'] }} órdenes completadas</div></div>
    @if ($surveys->isNotEmpty())
        @foreach ($Q as $key => [$kind, , $short])
            @php($vals = $surveys->map(fn ($s) => $kind === 'yesno' ? ($s->{$key} ? 5 : 1) : (int) $s->{$key}))
            <div><div class="muted small">{{ $short }}</div><div style="font-size:20px;font-weight:600">{{ round($vals->avg() * 20, 1) }} %</div>
                <div class="muted small">@if ($kind === 'yesno'){{ $surveys->where($key, true)->count() }} sí · {{ $surveys->where($key, false)->count() }} no @else {{ \App\Models\OrderSurvey::fmt($vals->avg()) }} de 5 @endif</div></div>
        @endforeach
    @endif
</div>

@if ($surveys->isEmpty())
    <div class="alert warn">No hay encuestas de las órdenes completadas en este mes.</div>
@else
<div class="card" style="padding:0;overflow-x:auto">
    <table class="small">
        <tr><th>Orden</th><th>Cliente</th><th>Completada</th>@foreach ($Q as [, , $short])<th>{{ $short }}</th>@endforeach<th>Puntuación</th><th>Comentario</th><th>Encuestó</th></tr>
        @foreach ($surveys as $s)
            <tr>
                <td>@if ($s->order)@can('orders.view')<a href="{{ route('orders.show', $s->order) }}">{{ $s->order->code }}</a>@else{{ $s->order->code }}@endcan @endif</td>
                <td>{{ $s->order?->client_name ?? '—' }}</td>
                <td>{{ $s->order?->completed_at?->format('d/m/Y') ?? '—' }}</td>
                @foreach ($Q as $key => [$kind])
                    <td>@if ($kind === 'yesno')<span @style(['color:var(--bad);font-weight:600' => ! $s->{$key}])>{{ $s->{$key} ? 'Sí' : 'No' }}</span>@else<span @style(['color:var(--bad);font-weight:600' => $s->{$key} <= 2])>{{ $s->{$key} }}/5</span>@endif</td>
                @endforeach
                <td><b>{{ round($s->score * 20, 1) }} %</b> <span class="muted">({{ \App\Models\OrderSurvey::fmt($s->score) }})</span></td>
                <td>{{ $s->comment ?: '—' }}</td>
                <td>{{ $s->surveyor?->name ?? '—' }}<div class="muted">{{ $s->created_at?->format('d/m/Y h:i A') }}</div></td>
            </tr>
        @endforeach
    </table>
</div>
@endif
<p class="muted small">Sí vale 5 y no vale 1; las de 1 a 5, su valor. La puntuación es el promedio y 5 = 100 %. Cuentan las órdenes completadas en el mes, también como compañero de brigada.</p>
@endsection
