@extends('layouts.app')
@section('title', 'Nuevo usuario')
@section('content')
<div class="head"><div><h1>Nuevo usuario</h1>
    <p class="muted">Se generará una contraseña temporal que deberá cambiar en su primer acceso.</p></div>
    <a class="btn ghost" href="{{ route('admin.users.index') }}">Volver</a></div>
<form class="card" method="post" action="{{ route('admin.users.store') }}" style="max-width:720px">
    @csrf
    <div class="grid g2">
        <div class="field"><label for="username">Usuario</label>
            <input id="username" name="username" type="text" value="{{ old('username') }}" required maxlength="80" pattern="[A-Za-z0-9._\-]+" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false">
            <div class="muted small">Letras, números, punto, guion y guion bajo.</div></div>
        <div class="field"><label for="email">Correo (opcional)</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" maxlength="190"></div>
        <div class="field"><label for="name">Nombre completo</label>
            <input id="name" name="name" type="text" value="{{ old('name') }}" required maxlength="190"></div>
        <div class="field"><label for="display_name">Nombre a mostrar (opcional)</label>
            <input id="display_name" name="display_name" type="text" value="{{ old('display_name') }}" maxlength="190"></div>
    </div>
    @can('users.access')
        <div class="field"><label>Roles</label>
            @foreach ($roles as $role)
                <label class="check"><input type="checkbox" name="roles[]" value="{{ $role->slug }}" @checked(in_array($role->slug, old('roles', [])))>
                    <span>{{ $role->name }} <span class="muted small">— {{ $role->description }}</span></span></label>
            @endforeach
            <div class="muted small">Solo puede otorgar roles cuyos permisos usted ya tiene.</div>
        </div>
    @else
        <p class="muted small">No tiene permiso para asignar roles; otra persona con ese permiso deberá hacerlo.</p>
    @endcan
    <button class="btn" type="submit">Crear usuario</button>
</form>
@endsection
