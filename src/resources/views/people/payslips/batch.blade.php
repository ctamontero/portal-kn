@extends('layouts.app')
@section('title', 'Comprobantes de pago · '.$label)
@section('content')
@include('people.payslips._style')
<div class="head no-print"><div><h1>Comprobantes de pago · {{ $label }}</h1>
    <p class="muted">{{ count($slips) }} comprobante(s) · {{ $source === 'sicf' ? 'Nómina (SICF)' : 'Portal anterior' }} · total neto RD$ {{ number_format($total, 2) }}. Uno por página al imprimir.</p></div>
    <div style="display:flex;gap:8px"><a class="btn ghost" href="{{ route('people.payslips.index') }}">Volver</a>
        @if ($slips)<button class="btn" type="button" onclick="window.print()">🖨 Imprimir todos</button>@endif</div>
</div>
@foreach ($problems as $err)<div class="alert warn no-print">{{ $err }}</div>@endforeach
@forelse ($slips as $s)
    @include('people.payslips._slip', ['employee' => $s['employee'], 'p' => $s['p'], 'source' => $s['source']])
@empty
    <div class="card muted">Ningún empleado tiene comprobante en ese período.</div>
@endforelse
@endsection
