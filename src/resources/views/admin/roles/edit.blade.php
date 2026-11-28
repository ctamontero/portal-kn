@extends('layouts.app')
@section('title', $role->name)
@section('content')
@php($canEdit = auth()->user()->hasPermission('roles.manage') && $role->slug !== \App\Models\User::SUPERUSER_ROLE)
<div class="head"><div><h1>{{ $role->name }}</h1><p class="muted">{{ $role->description }}</p></div>
    <a class="btn ghost" href="{{ route('admin.roles.index') }}">Volver</a></div>
@if ($role->slug === \App\Models\User::SUPERUSER_ROLE)
    <div class="alert warn">El rol Superusuario siempre tiene todos los permisos y no se puede modificar.</div>
@endif
<form class="card" method="post" action="{{ route('admin.roles.update', $role) }}">
    @csrf @method('PUT')
    <fieldset @disabled(! $canEdit) style="border:0;padding:0;margin:0">
        <div class="grid g2">
        @foreach ($permissions as $module => $group)
            <div class="perm-group"><h3>{{ $module }}</h3>
                @foreach ($group as $permission)
                    <label class="check"><input type="checkbox" name="permissions[]" value="{{ $permission->slug }}"
                        @checked(in_array($permission->slug, old('permissions', $role->permissions->pluck('slug')->all())))>
                        <span>{{ $permission->name }}<br><span class="mono muted">{{ $permission->slug }}</span></span></label>
                @endforeach
            </div>
        @endforeach
        </div>
        @if ($canEdit)
            <div class="field" style="max-width:520px"><label for="reason">Motivo del cambio</label>
                <input id="reason" name="reason" type="text" required minlength="5" maxlength="500"></div>
            <p class="muted small">Solo puede añadir o quitar permisos que usted mismo tiene. El cambio aplica de inmediato a todos los usuarios del rol.</p>
            <button class="btn" type="submit">Guardar permisos</button>
        @endif
    </fieldset>
</form>
@endsection
