@extends('layouts.app')
@section('title', 'Comprobante de pago · '.$employee->fullName())
@section('content')
@include('people.payslips._style')
<div class="head no-print"><div><h1>Comprobante de pago</h1><p class="muted"><a href="{{ route('people.payslips.employee', $employee) }}">← Comprobantes de {{ $employee->fullName() }}</a></p></div>
@if ($result['status'] === 'ok')<button class="btn" type="button" onclick="window.print()">🖨 Imprimir</button>@endif</div>
@if ($result['status'] !== 'ok')
    <div class="alert warn">{{ $result['message'] }}</div>
@else
    @include('people.payslips._slip', ['p' => $result['data'], 'source' => 'Nómina (SICF)'])
@endif
@endsection
