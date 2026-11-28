@extends('layouts.app')
@section('title', 'Asistencia · '.$employee->fullName())
@section('content')
<div class="head"><div><h1>{{ $employee->fullName() }}</h1><p class="muted">{{ $employee->position_title }} · Horario: {{ $employee->schedule()?->name ?? '—' }} · Código del reloj: {{ $employee->attendance_code ?? '—' }}</p></div>@include('attendance._month_nav')</div>
@include('attendance._tabs')
@include('attendance._summary', ['s' => $summary])
<div class="card" style="padding:0">@include('attendance._days', ['days' => $summary['days']])</div>
<div class="grid g2">
    <div class="card">
        <h2>Marcajes de {{ $month->translatedFormat('F') }}</h2>
        <table>
            <tr><th>Fecha y hora</th><th>Tipo</th><th>Origen</th><th>Lugar</th><th></th></tr>
            @forelse ($marks as $m)
                <tr @style(['opacity:.55' => $m->voided_at])>
                    <td>{{ $m->marked_at->format('d/m h:i A') }}</td>
                    <td>{{ $m->typeLabel() }}</td>
                    <td>{{ $m->sourceLabel() }}@if ($m->source === 'manual')<div class="muted small">{{ $m->user?->label() }}: {{ $m->note }}</div>@endif</td>
                    <td class="small">@if ($m->mapsUrl())<a href="{{ $m->mapsUrl() }}" target="_blank" rel="noopener">📍 {{ $m->distance_m !== null ? $m->distance_m.' m' : 'mapa' }}</a>@elseif ($m->note)<span class="muted">{{ $m->source === 'manual' ? '' : $m->note }}</span>@endif
                        @if ($m->photo_path) · <a href="{{ route('attendance.photo', $m) }}" target="_blank">foto</a>@endif</td>
                    <td>@if ($m->approval === 'pending')<span class="badge warn">Por aprobar</span>@elseif ($m->approval === 'rejected')<span class="badge off" title="{{ $m->review_note }}">Rechazado</span>@endif
                        @if ($m->voided_at)<span class="badge off" title="{{ $m->void_reason }}">Anulado</span>
                        @elseif (auth()->user()->hasPermission('attendance.manage'))
                            <form method="post" action="{{ route('attendance.void', $m) }}" onsubmit="var r=prompt('Motivo de la anulación:');if(!r)return false;this.reason.value=r;">@csrf @method('put')<input type="hidden" name="reason"><button class="btn ghost sm" type="submit">Anular</button></form>
                        @endif</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">Sin marcajes.</td></tr>
            @endforelse
        </table>
    </div>
    @if (auth()->user()->hasPermission('attendance.manage') || auth()->user()->hasPermission('attendance.register'))
        <div class="card">
            <h2>Marcaje manual</h2>
            <p class="muted small">Para olvidos o fallas del reloj. Queda registrado quién lo hizo y por qué.@unless (auth()->user()->hasPermission('attendance.approve')) Queda por aprobar.@endunless</p>
            <form method="post" action="{{ route('attendance.manual', $employee) }}">
                @csrf
                <div class="field"><label for="marked_at">Fecha y hora</label><input type="datetime-local" id="marked_at" name="marked_at" max="{{ now()->format('Y-m-d\TH:i') }}" value="{{ old('marked_at') }}" required></div>
                <div class="field"><label for="type">Tipo</label><select id="type" name="type"><option value="in">Entrada</option><option value="out">Salida</option></select></div>
                <div class="field"><label for="reason">Motivo</label><input type="text" id="reason" name="reason" value="{{ old('reason') }}" required minlength="5" maxlength="500"></div>
                <button class="btn" type="submit">Registrar</button>
            </form>
        </div>
    @endif
</div>
@endsection
