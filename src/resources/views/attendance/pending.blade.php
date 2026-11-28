@extends('layouts.app')
@section('title', 'Asistencia por aprobar')
@section('content')
<div class="head"><div><h1>Asistencia por aprobar</h1><p class="muted">Marcajes registrados por la oficina. No cuentan hasta aprobarlos. Lo que usted registró, o su propia asistencia, lo aprueba otra persona.</p></div></div>
@include('attendance._tabs')
@if ($marks->isEmpty())
    <div class="card muted">No hay nada por aprobar.</div>
@else
    <form method="post" action="{{ route('attendance.approve-all') }}" id="todo">@csrf
        @foreach ($marks as $m)<input type="hidden" name="ids[]" value="{{ $m->id }}">@endforeach
        <button class="btn" type="submit" style="margin-bottom:10px" onclick="return confirm('¿Aprobar los {{ $marks->count() }} marcajes?')">Aprobar todo ({{ $marks->count() }})</button>
    </form>
    <div class="card" style="padding:0">
        <table>
            <tr><th>Empleado</th><th>Marcaje</th><th>Registró</th><th>Motivo</th><th style="width:330px"></th></tr>
            @foreach ($marks as $m)
                <tr>
                    <td><a href="{{ route('attendance.employee', $m->employee) }}">{{ $m->employee->fullName() }}</a></td>
                    <td>{{ $m->typeLabel() }} · {{ $m->marked_at->format('d/m/Y h:i A') }}</td>
                    <td class="small">{{ $m->user?->label() }}<div class="muted">{{ $m->created_at?->format('d/m H:i') }}</div></td>
                    <td class="small">{{ $m->note }}</td>
                    <td>
                        <form method="post" action="{{ route('attendance.review', $m) }}" style="display:flex;gap:6px">
                            @csrf @method('put')
                            <input name="note" placeholder="Nota (obligatoria si rechaza)" maxlength="500" style="min-width:0">
                            <button class="btn sm" name="decision" value="approve" type="submit">Aprobar</button>
                            <button class="btn danger sm" name="decision" value="reject" type="submit">Rechazar</button>
                        </form>
                    </td>
                </tr>
            @endforeach
        </table>
    </div>
@endif
@endsection
