@extends('layouts.app')
@section('title', 'Configuración · Apertura de turno')
@section('content')
@php($money = fn ($v) => $v === null ? '' : number_format((float) $v, 2))
<div class="head"><div><h1>Apertura de turno</h1>
    <p class="muted">Quién poncha, a quién ve la secretaría en el pase de lista y las reglas para confirmar la apertura.
        La ubicación de la oficina, el radio del GPS y la conexión del ponchador están en <a href="{{ route('attendance.settings') }}">Ponchador y asistencia</a>.</p></div></div>
<form method="post" action="{{ route('admin.settings.shift.update') }}">
    @csrf @method('PUT')
    <div class="card">
        <h2>Reglas</h2>
        <label style="display:flex;gap:8px;align-items:center;margin-bottom:8px"><input type="hidden" name="shift_require_all" value="0">
            <input type="checkbox" name="shift_require_all" value="1" @checked($settings->shift_require_all)> Para confirmar, todo el personal del pase de lista debe quedar presente o ausente (y quien abre, ponchado)</label>
        <label style="display:flex;gap:8px;align-items:center;margin-bottom:12px"><input type="hidden" name="shift_require_cash" value="0">
            <input type="checkbox" name="shift_require_cash" value="1" @checked($settings->shift_require_cash)> El efectivo en caja chica y en caja general son obligatorios</label>
        <div class="grid g2">
            <div><label>Monto sugerido · efectivo en caja chica</label><input name="shift_petty_default" inputmode="decimal" value="{{ old('shift_petty_default', $money($settings->shift_petty_default)) }}" placeholder="Vacío = sin sugerencia"></div>
            <div><label>Monto sugerido · efectivo en caja general</label><input name="shift_general_default" inputmode="decimal" value="{{ old('shift_general_default', $money($settings->shift_general_default)) }}" placeholder="Vacío = sin sugerencia"></div>
        </div>
    </div>
    <div class="card" style="padding:0">
        <h2 style="padding:12px 14px 0">Personal</h2>
        <p class="muted small" style="padding:0 14px">«Poncha»: se le pide asistencia (pase de lista y avisos de ponche tarde). «La ve la secretaría»: aparece en el pase de lista de la apertura de turno.</p>
        <table>
            <tr><th>Empleado</th><th>Usuario</th><th style="text-align:center">Poncha</th><th style="text-align:center">La ve la secretaría</th></tr>
            @foreach ($employees as $e)
                <tr>
                    <td><b>{{ $e->fullName() }}</b> <span class="muted small">{{ $e->position_title }}</span></td>
                    <td class="small">{{ $e->user?->username ?? '—' }}</td>
                    <td style="text-align:center"><input type="checkbox" name="employees[{{ $e->id }}][punches]" value="1" @checked($e->punches) data-p="{{ $e->id }}"></td>
                    <td style="text-align:center"><input type="checkbox" name="employees[{{ $e->id }}][shift_visible]" value="1" @checked($e->shift_visible) data-v="{{ $e->id }}" @disabled(! $e->punches)></td>
                </tr>
            @endforeach
        </table>
    </div>
    <div class="card"><button class="btn" type="submit">Guardar</button></div>
</form>
<script>
document.querySelectorAll('input[data-p]').forEach(function (p) {
    p.addEventListener('change', function () { var v = document.querySelector('input[data-v="' + p.dataset.p + '"]'); if (v) { v.disabled = !p.checked; } });
});
</script>
@endsection
