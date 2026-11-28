@extends('layouts.app')
@section('title', $title)
@section('content')
<div class="head"><div><h1>{{ $title }}</h1><p class="muted">{{ $closed }} cerrado(s){{ $drafts ? ' · '.$drafts.' en borrador (no cuentan como cerrados)' : '' }}</p></div>
<div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center" class="no-print">
    <form method="get" style="display:flex;gap:6px"><input type="month" name="mes" value="{{ $month }}"><button class="btn ghost sm" type="submit">Mes</button></form>
    <form method="get" style="display:flex;gap:6px"><input type="date" name="desde" value="{{ $from->toDateString() }}"><input type="date" name="hasta" value="{{ $to->toDateString() }}"><button class="btn ghost sm" type="submit">Rango</button></form>
    <button class="btn ghost sm" type="button" onclick="window.print()">Imprimir</button>
</div></div>
<div class="grid g4">
    <div class="card stat"><b>{{ number_format($totals['gross_income'], 2) }}</b><span>Ingresos (efectivo {{ number_format($totals['cash_income'], 2) }} · transf. {{ number_format($totals['transfer_income'], 2) }})</span></div>
    <div class="card stat"><b>{{ number_format($totals['total_expenses'], 2) }}</b><span>Gastos (caja general {{ number_format($totals['office_expenses'], 2) }} · caja chica {{ number_format($totals['petty_cash_expenses'], 2) }} · combustible {{ number_format($totals['fuel_expenses'], 2) }})</span></div>
    <div class="card stat"><b>{{ number_format($totals['balance'], 2) }}</b><span>Balance</span></div>
    <div class="card stat"><b>{{ (int) $totals['tickets_closed'] }}</b><span>Órdenes completadas · {{ (int) $totals['tickets_total'] }} creadas</span></div>
</div>
<div class="card" style="padding:0">
    <table>
        <tr><th>Día</th><th>Efectivo</th><th>Transf.</th><th>Caja general</th><th>Caja chica</th><th>Combustible</th><th>Balance</th><th>Órdenes</th><th>Estado</th><th>Notas</th></tr>
        @forelse ($rows as $r)
            <tr>
                <td><a href="{{ route('cash.closing', ['fecha' => $r->report_date->toDateString()]) }}">{{ $r->report_date->format('d/m/Y') }}</a></td>
                <td class="mono">{{ number_format($r->cash_income, 2) }}</td><td class="mono">{{ number_format($r->transfer_income, 2) }}</td>
                <td class="mono">{{ number_format($r->office_expenses, 2) }}</td><td class="mono">{{ number_format($r->petty_cash_expenses, 2) }}</td>
                <td class="mono">{{ number_format($r->fuel_expenses, 2) }}</td>
                <td class="mono"><b>{{ number_format($r->balance, 2) }}</b></td>
                <td class="small">{{ $r->tickets_closed }} / {{ $r->tickets_total }}</td>
                <td class="small">@if ($r->isApproved())Aprobado · {{ $r->approver?->label() }}@if ($r->inSicf()) · SICF {{ $r->sicf_reference }}@endif @elseif ($r->isClosed())<span class="badge warn">Por aprobar</span> · {{ $r->closer?->label() }}@else<span class="badge warn">Borrador</span>@endif</td>
                <td class="small muted">{{ \Illuminate\Support\Str::limit($r->notes, 80) }}</td>
            </tr>
        @empty
            <tr><td colspan="10" class="muted">No hay cierres en este período.</td></tr>
        @endforelse
    </table>
</div>
<style>@media print{.side,.no-print,.top{display:none!important}main{margin:0!important}}</style>
@endsection
