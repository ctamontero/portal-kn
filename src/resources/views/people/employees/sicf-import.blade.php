@extends('layouts.app')
@section('title', 'Importar del SICF')
@section('content')
{{-- 2.56 · empleados del SICF → fichas del portal (+ usuarios) --}}
<div class="head"><div><h1>Importar empleados del SICF</h1>
    <p class="muted">Se consulta el SICF (solo lectura). Cada empleado elegido queda con su ficha enlazada y, si lo marca, con su usuario y una contraseña temporal
        que deberá cambiar al entrar. Si ya hay una ficha con la misma cédula, se enlaza en vez de duplicarla.</p></div>
    <a class="btn ghost" href="{{ route('people.employees.index') }}">Volver a empleados</a>
</div>
@error('sicf')<div class="card" style="border-color:var(--bad)"><b>{{ $message }}</b></div>@enderror
@if ($result)
    <div class="card">
        @if ($result['users'])
            <h2 style="margin-top:0">Usuarios creados · anote o entregue estas contraseñas ahora</h2>
            <p class="muted small">Solo se muestran esta vez. Cada persona debe cambiarla al entrar.</p>
            <table class="table"><thead><tr><th>Nombre</th><th>Usuario</th><th>Contraseña temporal</th></tr></thead><tbody>
            @foreach ($result['users'] as $u)<tr><td>{{ $u['name'] }}</td><td class="mono">{{ $u['username'] }}</td><td class="mono">{{ $u['password'] }}</td></tr>@endforeach
            </tbody></table>
        @endif
        @if ($result['errors'])
            <h2>No se importaron</h2><ul>@foreach ($result['errors'] as $e)<li>{{ $e }}</li>@endforeach</ul>
        @endif
    </div>
@endif
@if ($dir['status'] !== 'ok')
    <div class="card"><p style="margin:0">{{ $dir['message'] }}</p></div>
@else
<div class="card">
    <p class="small" style="margin-top:0">
        <a href="?ver=nuevos" @class(['btn sm', 'ghost' => $show === 'todos'])>Por importar ({{ $counts['nuevos'] }})</a>
        <a href="?ver=todos" @class(['btn sm', 'ghost' => $show !== 'todos'])>Todos ({{ $counts['todos'] }})</a>
    </p>
    @if ($rows->isEmpty())
        <p class="muted">Todos los empleados del SICF ya están en el portal.</p>
    @else
    <form method="post" action="{{ route('people.employees.sicf-import.store') }}" onsubmit="return confirm('¿Importar los empleados marcados?')">
        @csrf
        <table class="table"><thead><tr>
            <th><input type="checkbox" onclick="document.querySelectorAll('.pick:not(:disabled)').forEach(c=>c.checked=this.checked)" title="Todos"></th>
            <th>Empleado (SICF)</th><th>Cédula</th><th>Estado</th>
            @if ($canUsers)<th>Crear usuario</th><th>Usuario</th><th>Rol</th>@endif
        </tr></thead><tbody>
        @foreach ($rows as $r)
            @php($ok = in_array($r['state'], ['new', 'same_document'], true) || ($r['state'] === 'linked'))
            <tr>
                <td><input class="pick" type="checkbox" name="pick[]" value="{{ $r['id'] }}" @disabled(! $ok)></td>
                <td><b>{{ $r['first_name'] }} {{ $r['last_name'] }}</b><div class="muted small">{{ $r['code'] }} {{ $r['position'] ? '· '.$r['position'] : '' }} {{ $r['is_active'] ? '' : '· inactivo en el SICF' }}</div></td>
                <td class="mono">{{ $r['document_number'] ?: '—' }}</td>
                <td class="small">
                    @switch($r['state'])
                        @case('new') Nuevo @break
                        @case('same_document') <a href="{{ route('people.employees.show', $r['portal_employee_id']) }}">Ya hay ficha con esa cédula</a>: se enlaza @break
                        @case('linked') <a href="{{ route('people.employees.show', $r['portal_employee_id']) }}">Ya en el portal</a> (solo crear usuario) @break
                        @case('duplicated') Cédula repetida en el SICF @break
                        @default Sin cédula en el SICF
                    @endswitch
                </td>
                @if ($canUsers)
                    <td><input type="checkbox" name="user[{{ $r['id'] }}]" value="1" @checked($r['state'] !== 'linked') @disabled(! $ok)></td>
                    <td><input name="username[{{ $r['id'] }}]" value="{{ $r['suggested_username'] }}" maxlength="60" style="max-width:160px" @disabled(! $ok)></td>
                    <td><select name="roles[{{ $r['id'] }}]" @disabled(! $ok)><option value="">Sin rol</option>
                        @foreach ($roles as $role)<option value="{{ $role->slug }}" @selected($role->slug === 'tecnico')>{{ $role->name }}</option>@endforeach
                    </select></td>
                @endif
            </tr>
        @endforeach
        </tbody></table>
        <button class="btn" type="submit">Importar marcados</button>
    </form>
    @endif
</div>
@endif
@endsection
