@extends('layouts.app')
@section('title', 'Registrar asistencia')
@section('content')
<div class="head"><div><h1>Registrar asistencia</h1><p class="muted">Entrada y salida del personal para un día.@if ($pending) Lo que registre queda <b>por aprobar</b> por la gerencia, el/la encargado/a o un superusuario, y no cuenta hasta entonces.@endif</p></div>
<form method="get" style="display:flex;gap:6px"><input type="date" name="fecha" value="{{ $date->toDateString() }}" max="{{ today()->toDateString() }}"><button class="btn ghost sm" type="submit">Ver día</button></form></div>
@include('attendance._tabs')
<form method="post" action="{{ route('attendance.register.store') }}">
    @csrf
    <input type="hidden" name="date" value="{{ $date->toDateString() }}">
    <div class="card" style="padding:0">
        <table>
            <tr><th>Empleado</th><th>Ya registrado</th><th style="width:130px">Entrada</th><th style="width:130px">Salida</th></tr>
            @foreach ($employees as $e)
                <tr>
                    <td>{{ $e->fullName() }} <span class="muted small">{{ $e->position_title }}</span></td>
                    <td class="small">@foreach (($existing[$e->id] ?? collect()) as $m){{ $m->typeLabel() }} {{ $m->marked_at->format('h:i A') }}@if ($m->approval === 'pending') <span class="badge warn">por aprobar</span>@endif<br>@endforeach</td>
                    <td><input type="time" name="rows[{{ $e->id }}][in]" value="{{ old('rows.'.$e->id.'.in') }}"></td>
                    <td><input type="time" name="rows[{{ $e->id }}][out]" value="{{ old('rows.'.$e->id.'.out') }}"></td>
                </tr>
            @endforeach
        </table>
    </div>
    <div class="card">
        <div class="field"><label for="reason">Motivo</label><input id="reason" name="reason" required minlength="5" maxlength="500" value="{{ old('reason', 'Registro de asistencia por la oficina') }}"></div>
        <button class="btn" type="submit">Registrar</button>
        <span class="muted small">Deje en blanco lo que no quiera registrar. Su propia asistencia la registra otra persona.</span>
    </div>
</form>
@endsection
