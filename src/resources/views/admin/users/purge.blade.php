@extends('layouts.app')
@section('title', 'Eliminar desde la raíz')
@section('content')
{{-- 2.56 · borrado total, solo superusuarios, doble confirmación --}}
<div class="head"><div><h1>Eliminar desde la raíz · {{ $user->deleted_username ?? $user->username }}</h1>
    <p class="muted">Borra para siempre la cuenta{{ $employee ? ', la ficha de '.$employee->first_name.' '.$employee->last_name : '' }} y todo lo que depende de ellas
        (asistencia, ubicaciones, recorridos, permisos, documentos, fotos, rostro, dispositivos, mensajes…). Lo que es de la empresa
        (órdenes, cierres, combustible, auditoría) se conserva, pero queda sin su nombre. <b>No se puede deshacer.</b></p></div>
    <a class="btn ghost" href="{{ route('admin.users.edit', $user) }}">Cancelar</a>
</div>
@if ($preview['blockers'])
    <div class="alert bad">No se puede borrar desde la raíz: tiene registros de la empresa que deben conservar quién los hizo
        ({{ \App\Domain\Identity\RootPurge::describeBlockers($preview['blockers']) }}). Use «Eliminar usuario» en su ficha (lo retira y conserva ese historial).</div>
@endif
@error('purge')<div class="card" style="border-color:var(--bad)"><b>{{ $message }}</b></div>@enderror
<div class="card">
    <h2 style="margin-top:0">Qué pasará</h2>
    @if ($employee)
        <p class="small">@if ($withEmployee)Incluye la ficha de empleado. <a href="?ficha=0">Conservar la ficha</a>@else La ficha de empleado se conserva (sin usuario). <a href="?ficha=1">Incluir la ficha</a>@endif</p>
    @endif
    <p><b>{{ $preview['deleted'] + 1 + ($withEmployee ? 1 : 0) }}</b> registro(s) se borran · <b>{{ $preview['files'] }}</b> archivo(s) · <b>{{ $preview['kept'] }}</b> registro(s) quedan sin su nombre.</p>
    @if ($preview['tables'])
    <table class="table small"><thead><tr><th>Tabla</th><th>Se borran</th><th>Quedan sin nombre</th></tr></thead><tbody>
        @foreach ($preview['tables'] as $t => $n)<tr><td class="mono">{{ $t }}</td><td>{{ $n['delete'] ?: '' }}</td><td>{{ $n['null'] ?: '' }}</td></tr>@endforeach
    </tbody></table>
    @endif
</div>
<form class="card" method="post" action="{{ route('admin.users.purge.destroy', $user) }}"
      onsubmit="return confirm('Última confirmación: se borrará TODO de {{ $user->deleted_username ?? $user->username }} y no se puede deshacer. ¿Continuar?')">
    @csrf @method('DELETE')
    <input type="hidden" name="with_employee" value="{{ $withEmployee ? 1 : 0 }}">
    <div class="field"><label>Motivo</label><input name="reason" value="{{ old('reason') }}" required minlength="5" maxlength="500"></div>
    <div class="field"><label>1.ª confirmación · escriba <span class="mono">{{ $user->deleted_username ?? $user->username }}</span></label>
        <input name="confirm_username" required autocomplete="off"></div>
    <div class="field"><label>2.ª confirmación · su contraseña de superusuario</label><input type="password" name="password" required autocomplete="current-password"></div>
    <label class="small"><input type="checkbox" name="understood" value="1" required> Entiendo que se borra para siempre y no se puede deshacer.</label>
    @error('understood')<div class="small" style="color:var(--bad)">{{ $message }}</div>@enderror
    <div style="margin-top:12px"><button class="btn danger" type="submit">Eliminar desde la raíz</button></div>
</form>
@endsection
