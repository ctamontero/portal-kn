@extends('layouts.app')
@section('title', 'Usuarios')
@section('content')
<div class="head">
    <div><h1>Usuarios</h1><p class="muted">{{ $users->total() }} usuario(s)</p></div>
    @can('users.manage')<a class="btn" href="{{ route('admin.users.create') }}">Nuevo usuario</a>@endcan
</div>
<form class="card" method="get" style="display:flex;gap:10px;padding:14px">
    <input type="search" name="q" value="{{ $q }}" placeholder="Buscar por usuario, nombre o correo" aria-label="Buscar">
    @if ($deleted)<input type="hidden" name="eliminados" value="1">@endif
    <button class="btn ghost" type="submit">Buscar</button>
    @if (auth()->user()->isSuperuser())
        <a class="btn ghost" href="{{ route('admin.users.index', $deleted ? [] : ['eliminados' => 1]) }}">{{ $deleted ? 'Ver usuarios' : 'Ver eliminados' }}</a>
    @endif
</form>
@if ($deleted)<p class="muted">Usuarios eliminados que tenían historial: sin acceso y con su nombre de usuario libre. Se conservan para que sus registros pasados sigan mostrando quién fue.</p>@endif
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <thead><tr><th>Usuario</th><th>Nombre</th><th>Roles</th><th>Estado</th><th>Último acceso</th></tr></thead>
        <tbody>
        @forelse ($users as $u)
            <tr>
                <td><a href="{{ route('admin.users.edit', $u) }}" class="mono">{{ $u->username }}</a></td>
                <td>{{ $u->name }}@if ($u->email)<div class="muted small">{{ $u->email }}</div>@endif</td>
                <td>@foreach ($u->roles as $r)<span class="badge">{{ $r->name }}</span> @endforeach</td>
                <td>@if ($u->isDeleted())<span class="badge bad">Eliminado {{ $u->deleted_at->format('d/m/Y') }}</span><div class="muted small">era «{{ $u->deleted_username }}»</div>@elseif ($u->is_active)<span class="badge ok">Activo</span>@else<span class="badge off">Inactivo</span>@endif
                    @if ($u->must_change_password)<div class="muted small">Debe cambiar contraseña</div>@endif</td>
                <td class="small">{{ $u->last_login_at?->format('d/m/Y H:i') ?? '—' }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">Sin resultados.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $users->links() }}
@endsection
