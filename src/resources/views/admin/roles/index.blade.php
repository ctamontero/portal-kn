@extends('layouts.app')
@section('title', 'Roles y permisos')
@section('content')
<div class="head"><div><h1>Roles y permisos</h1>
    <p class="muted">{{ $permissionTotal }} permisos definidos. Para un caso puntual use una excepción en el usuario en lugar de cambiar el rol.</p></div></div>
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <thead><tr><th>Rol</th><th>Descripción</th><th>Permisos</th><th>Usuarios</th></tr></thead>
        <tbody>
        @foreach ($roles as $role)
            <tr>
                <td><a href="{{ route('admin.roles.edit', $role) }}">{{ $role->name }}</a><div class="mono muted">{{ $role->slug }}</div></td>
                <td class="muted">{{ $role->description }}</td>
                <td>{{ $role->permissions_count }} / {{ $permissionTotal }}</td>
                <td>{{ $role->users_count }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
</div>
@endsection
