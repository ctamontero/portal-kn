@extends('layouts.app')
@section('title', ($ev->template['title'] ?? 'Evaluación en campo'))
@section('content')
<link rel="stylesheet" href="{{ asset('css/induccion.css') }}?v={{ config('portalkn.version') }}">
@php($t = $ev->template)
@php($ro = $blank || $ev->isFinal() || ! auth()->user()->hasPermission('training.evaluate'))
<div class="head noprint"><div><h1>{{ $t['title'] }}</h1></div>
    <div style="display:flex;gap:8px"><a class="btn ghost" href="{{ route('training.admin') }}">Gestión</a><button class="btn" type="button" onclick="window.print()">🖨 Imprimir / PDF</button></div></div>
@if ($errors->has('evaluacion'))<div class="alert bad noprint">{{ $errors->first('evaluacion') }}</div>@endif

<form method="post" action="{{ $blank ? '#' : route('training.field.save', $ev) }}" class="card">@csrf
    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
        <div><div class="muted small">Soluciones Liven, S.R.L. · Kamsys Network</div><h2 style="margin:2px 0">{{ $t['title'] }}</h2>
            <div class="muted small">{{ $ev->course?->title }}{{ $ev->course ? ' · v'.$ev->course->version : '' }}</div></div>
        @if (! $blank && $ev->isFinal())<div style="text-align:right"><span class="badge {{ $ev->decision === 'apto' ? 'ok' : ($ev->decision === 'observaciones' ? 'warn' : 'bad') }}" style="font-size:14px">{{ \App\Models\Training\FieldEvaluation::DECISIONS[$ev->decision] }} · {{ $ev->score }} %</span>
            <div class="small muted">Cerrada el {{ $ev->finalized_at->format('d/m/Y H:i') }}</div></div>@endif
    </div>
    <table class="small" style="margin-top:10px">
        <tr><th style="width:22%">Empleado</th><td>{{ $blank ? '' : $ev->employee->fullName() }}</td><th style="width:16%">Fecha</th><td>@if ($ro){{ $ev->held_on?->format('d/m/Y') }}@else<input type="date" name="held_on" value="{{ old('held_on', $ev->held_on?->format('Y-m-d')) }}">@endif</td></tr>
        <tr><th>Lugar o cliente</th><td>@if ($ro){{ $ev->place }}@else<input name="place" value="{{ old('place', $ev->place) }}" maxlength="190">@endif</td><th>Orden</th><td>@if ($ro){{ $ev->order_ref }}@else<input name="order_ref" value="{{ old('order_ref', $ev->order_ref) }}" maxlength="60">@endif</td></tr>
        <tr><th>Evaluador</th><td colspan="3">{{ $blank ? '' : $ev->evaluator?->name }}</td></tr>
    </table>
    @if ($t['instructions'])<p class="small" style="margin:10px 0">{{ $t['instructions'] }}</p>@endif
    <p class="small muted">Escala: <b>Cumple</b> (1) · <b>Cumple con apoyo</b> (0.5) · <b>No cumple</b> (0) · <b>No aplica</b>. <span class="crit">⚠</span> = criterio crítico: si no se cumple, el resultado es «No apto todavía».
        Apto: {{ $t['pass'] }} % o más sin críticos fallidos; con observaciones: {{ $t['observations'] }} % a {{ $t['pass'] - 1 }} %.</p>

    <table class="small fe-table">
        @foreach ($t['sections'] as $s)
            <tr><th colspan="3">{{ $s['name'] }}</th></tr>
            @foreach ($s['items'] as $it)
                @php($r = $ev->results[$it['id']] ?? [])
                <tr><td style="width:46%">@if ($it['critical'])<span class="crit">⚠</span> @endif{{ $it['text'] }}@if ($it['evidence'])<div class="muted">Evidencia: {{ $it['evidence'] }}</div>@endif</td>
                    <td class="r">@foreach (\App\Models\Training\FieldEvaluation::RATINGS as $k => $v)
                        @if ($ro)<span style="margin-right:8px">@if ($blank)<span class="fe-box"></span>@else{{ ($r['rating'] ?? null) === $k ? '☑' : '☐' }}@endif {{ $v }}</span>
                        @else<label style="margin-right:8px;white-space:nowrap"><input type="radio" name="rating[{{ $it['id'] }}]" value="{{ $k }}" @checked(old('rating.'.$it['id'], $r['rating'] ?? null) === $k)> {{ $v }}</label>@endif
                    @endforeach</td>
                    <td>@if ($ro){{ $r['note'] ?? '' }}@else<input name="note[{{ $it['id'] }}]" value="{{ old('note.'.$it['id'], $r['note'] ?? '') }}" placeholder="Observación" style="width:100%">@endif</td></tr>
            @endforeach
        @endforeach
    </table>
    <div class="field" style="margin-top:12px"><label>Observaciones generales y plan de mejora</label>
        @if ($ro)<p class="small" style="min-height:{{ $blank ? '90px' : '0' }};border-bottom:{{ $blank ? '1px solid var(--line)' : '0' }}">{{ $ev->notes }}</p>@else<textarea name="notes" rows="4">{{ old('notes', $ev->notes) }}</textarea>@endif</div>
    @if (! $blank && $g && $g['score'] !== null && ! $ev->isFinal())<p class="small noprint">Hasta ahora: <b>{{ $g['score'] }} %</b> · {{ \App\Models\Training\FieldEvaluation::DECISIONS[$g['decision']] }} · faltan {{ $g['missing'] }} criterios.</p>@endif
    <div class="fe-sign"><div>Firma del evaluador</div><div>Firma del empleado evaluado</div></div>
    @unless ($ro)<div class="noprint" style="display:flex;gap:8px;margin-top:16px">
        <button class="btn ghost" name="accion" value="guardar" type="submit">Guardar borrador</button>
        <button class="btn" name="accion" value="cerrar" type="submit" onclick="return confirm('¿Cerrar la evaluación? Después no se puede cambiar.')">Cerrar y guardar en la ficha</button></div>@endunless
</form>
@endsection
