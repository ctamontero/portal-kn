@extends('layouts.app')
@section('title', (($result['data']['kind'] ?? null) === 'VACACIONES' ? 'Comprobante de pago de vacaciones' : 'Comprobante de pago').' · '.$employee->fullName())
@section('content')
@include('people.payslips._style')
<div class="head no-print"><div><h1>{{ ($result['data']['kind'] ?? null) === 'VACACIONES' ? 'Comprobante de pago de vacaciones' : 'Comprobante de pago' }}</h1><p class="muted"><a href="{{ route('people.payslips.employee', $employee) }}">← Comprobantes de {{ $employee->fullName() }}</a></p></div>
@if ($result['status'] === 'ok')<div style="display:flex;gap:8px;flex-wrap:wrap">
    @php($part = $result['data']['part'] ?? null)
    <a class="btn ghost" href="{{ route('people.payslips.pdf', array_filter(['employee' => $employee, 'payslip' => $result['data']['id'], 'parte' => $part])) }}" target="_blank">PDF</a>
    @include('people.payslips._send', ['source' => $part ? 'vacaciones' : 'sicf', 'ref' => $result['data']['id']])
    <button class="btn" type="button" onclick="window.print()">🖨 Imprimir</button></div>@endif</div>
@if ($result['status'] !== 'ok')
    <div class="alert warn">{{ $result['message'] }}</div>
@else
    @include('people.payslips._slip', ['p' => $result['data'], 'source' => 'Nómina (SICF)'])
@endif
@endsection
