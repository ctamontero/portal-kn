@extends('layouts.app')
@section('title', 'Documentos del cliente '.$nic)
@section('content')
<div class="head"><div><h1>Documentos del cliente</h1><p class="muted">{{ $client ?? 'Cliente' }} · NIC {{ $nic }} · contratos y hojas de servicio de cada orden trabajada.</p></div></div>
<div class="card" style="padding:0;overflow-x:auto">
    <table class="small">
        <tr><th>Documento</th><th>Número</th><th>Orden</th><th>Tipo</th><th>Técnico</th><th>Firma</th><th>Resultado</th><th></th></tr>
        @forelse ($docs as $doc)
            <tr>
                <td>{{ $doc->kindLabel() }}</td><td><b>{{ $doc->number }}</b></td>
                <td>@if ($doc->order)<a href="{{ route('orders.show', $doc->order) }}">{{ $doc->order->code }}</a>@endif</td>
                <td>{{ $doc->order?->type?->name ?? '—' }}</td><td>{{ $doc->order?->technician?->fullName() ?? '—' }}</td>
                <td>{{ $doc->signed_at?->format('d/m/Y h:i A') ?? ($doc->order?->client_absent_reason ? 'cliente no presente' : 'pendiente') }}</td>
                <td>{{ $doc->kind === 'support' ? ($doc->data['result'] ?? '—') : ($doc->data['plan_name'] ?? '—') }}</td>
                <td>@if ($doc->order)<a target="_blank" href="{{ route('orders.document.pdf', [$doc->order, 'doc' => $doc->kind === 'contract' ? 'contract' : 'support']) }}">PDF</a>@endif</td>
            </tr>
        @empty
            <tr><td colspan="8" class="muted">Este cliente aún no tiene documentos.</td></tr>
        @endforelse
    </table>
</div>
@endsection
