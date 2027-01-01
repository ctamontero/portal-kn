@extends('layouts.app')
@section('title', $user->username)
@section('content')
@php($me = auth()->user())
@php($locked = $user->isSuperuser() && ! $me->isSuperuser())
<div class="head">
    <div><h1>{{ $user->name }}</h1>
        <p class="muted"><span class="mono">{{ $user->username }}</span>
            · @if ($user->is_active)<span class="badge ok">Activo</span>@else<span class="badge off">Inactivo</span>@endif
            @if ($user->legacy_user_id) · <span class="badge">Migrado del portal anterior</span>@endif
            · Último acceso: {{ $user->last_login_at?->format('d/m/Y H:i') ?? 'nunca' }}</p></div>
    <a class="btn ghost" href="{{ route('admin.users.index') }}">Volver</a>
</div>
@if ($locked)
    <div class="alert warn">Solo un superusuario puede modificar a otro superusuario.</div>
@endif
@if ($user->isDeleted())
    <div class="alert bad">Usuario eliminado el {{ $user->deleted_at->format('d/m/Y H:i') }} (era «{{ $user->deleted_username }}»). Se conserva solo por su historial; no tiene acceso.</div>
    @if ($me->isSuperuser())<p class="small"><a class="btn ghost sm" href="{{ route('admin.users.purge', $user) }}">Eliminar desde la raíz…</a> (borra también su historial)</p>@endif
@endif
@if ($me->isSuperuser() && ! $user->isDeleted())
<details class="card" @if ($errors->hasAny(['username', 'password', 'confirm', 'employee_id'])) open @endif>
    <summary><b>Cuenta completa (superusuario)</b> <span class="muted small">— nombre de usuario, ficha, contraseña y eliminar</span></summary>
    <div class="grid g2" style="margin-top:12px;align-items:start">
        <form method="post" action="{{ route('admin.users.account', $user) }}">
            @csrf @method('PUT')
            <div class="field"><label>Nombre de usuario</label><input name="username" value="{{ old('username', $user->username) }}" required maxlength="60" class="mono" autocomplete="off">
                @error('username')<div class="small" style="color:var(--bad)">{{ $message }}</div>@enderror</div>
            <div class="field"><label>Nombre completo</label><input name="name" value="{{ old('name', $user->name) }}" required maxlength="190"></div>
            <div class="field"><label>Nombre a mostrar</label><input name="display_name" value="{{ old('display_name', $user->display_name) }}" maxlength="190"></div>
            <div class="field"><label>Correo</label><input type="email" name="email" value="{{ old('email', $user->email) }}" maxlength="190"></div>
            <div class="field"><label>Ficha de empleado enlazada</label>
                <select name="employee_id"><option value="">— Sin ficha —</option>
                    @foreach ($employees as $e)<option value="{{ $e->id }}" @selected((int) old('employee_id', $user->employee_id) === $e->id)>{{ $e->fullName() }}{{ $e->code ? ' · '.$e->code : '' }}</option>@endforeach
                </select><div class="muted small">Con ficha puede usar la app (autoservicio) y ver sus volantes.</div></div>
            <label class="check"><input type="hidden" name="must_change_password" value="0"><input type="checkbox" name="must_change_password" value="1" @checked($user->must_change_password)> <span>Debe cambiar la contraseña al entrar</span></label>
            <button class="btn" type="submit">Guardar cuenta</button>
        </form>
        <div>
            <form method="post" action="{{ route('admin.users.set-password', $user) }}" style="margin-bottom:18px">
                @csrf @method('PUT')
                <div class="field"><label>Nueva contraseña</label><input type="password" name="password" required minlength="10" autocomplete="new-password">
                    @error('password')<div class="small" style="color:var(--bad)">{{ $message }}</div>@enderror</div>
                <div class="field"><label>Repetirla</label><input type="password" name="password_confirmation" required autocomplete="new-password"></div>
                <div class="field"><label>Motivo</label><input name="reason" required minlength="5" maxlength="500"></div>
                <label class="check"><input type="checkbox" name="must_change_password" value="1" checked> <span>Pedir que la cambie al entrar</span></label>
                <button class="btn ghost" type="submit">Poner contraseña</button>
                <div class="muted small">Mínimo 10 caracteres con mayúscula, minúscula y número. No queda escrita en la auditoría.</div>
            </form>
            @unless ($me->is($user))
            <form method="post" action="{{ route('admin.users.destroy', $user) }}" onsubmit="return confirm('¿Eliminar el usuario {{ $user->username }}?')">
                @csrf @method('DELETE')
                <h2 style="margin-top:0">Eliminar usuario</h2>
                <p class="small">@if ($history === 0)No tiene historial: <b>se borrará de la base</b>.@else Tiene historial ({{ $history }} registro(s)): <b>quedará eliminado</b> — sin acceso, sin roles y con el nombre de usuario libre; sus registros pasados seguirán mostrando quién fue.@endif</p>
                <div class="field"><label>Motivo</label><input name="reason" required minlength="5" maxlength="500"></div>
                <div class="field"><label>Escriba <span class="mono">{{ $user->username }}</span> para confirmar</label><input name="confirm" required autocomplete="off">
                    @error('confirm')<div class="small" style="color:var(--bad)">{{ $message }}</div>@enderror</div>
                <button class="btn danger" type="submit">Eliminar usuario</button>
            </form>
            <p class="small" style="margin-top:10px">¿Debe desaparecer todo, no solo el acceso? <a class="btn ghost sm" href="{{ route('admin.users.purge', $user) }}">Eliminar desde la raíz…</a></p>
            @endunless
        </div>
    </div>
</details>
@endif

<div class="grid g2">
    <div class="card">
        <h2>Datos</h2>
        <form method="post" action="{{ route('admin.users.update', $user) }}">
            @csrf @method('PUT')
            <fieldset @disabled(! $me->hasPermission('users.manage') || $locked) style="border:0;padding:0;margin:0">
                <div class="field"><label for="name">Nombre completo</label>
                    <input id="name" name="name" type="text" value="{{ old('name', $user->name) }}" required maxlength="190"></div>
                <div class="field"><label for="display_name">Nombre a mostrar</label>
                    <input id="display_name" name="display_name" type="text" value="{{ old('display_name', $user->display_name) }}" maxlength="190"></div>
                <div class="field"><label for="email">Correo</label>
                    <input id="email" name="email" type="email" value="{{ old('email', $user->email) }}" maxlength="190"></div>
                @can('users.manage')<button class="btn" type="submit">Guardar datos</button>@endcan
            </fieldset>
        </form>
    </div>

    <div class="card">
        <h2>Estado y contraseña</h2>
        @can('users.manage')
            @unless ($locked)
                <form method="post" action="{{ route('admin.users.status', $user) }}" style="margin-bottom:18px">
                    @csrf @method('PUT')
                    <input type="hidden" name="active" value="{{ $user->is_active ? 0 : 1 }}">
                    <div class="field"><label for="status_reason">Motivo</label>
                        <input id="status_reason" name="reason" type="text" required minlength="5" maxlength="500"></div>
                    <button class="btn {{ $user->is_active ? 'danger' : '' }}" type="submit">{{ $user->is_active ? 'Desactivar usuario' : 'Activar usuario' }}</button>
                    <div class="muted small" style="margin-top:6px">Al desactivar se cierran sus sesiones abiertas.</div>
                </form>
            @endunless
        @endcan
        @can('users.reset_password')
            @unless ($locked)
                <form method="post" action="{{ route('admin.users.password', $user) }}">
                    @csrf @method('PUT')
                    <div class="field"><label for="pw_reason">Motivo del restablecimiento</label>
                        <input id="pw_reason" name="reason" type="text" required minlength="5" maxlength="500"></div>
                    <button class="btn ghost" type="submit">Generar contraseña temporal</button>
                </form>
            @endunless
        @endcan
    </div>
</div>

<div class="card">
    <h2>Roles</h2>
    <form method="post" action="{{ route('admin.users.roles', $user) }}">
        @csrf @method('PUT')
        <fieldset @disabled(! $me->hasPermission('users.access') || $locked) style="border:0;padding:0;margin:0">
            <div class="grid g2">
            @foreach ($roles as $role)
                <label class="check"><input type="checkbox" name="roles[]" value="{{ $role->slug }}" @checked($user->roles->contains('id', $role->id))>
                    <span>{{ $role->name }}<br><span class="muted small">{{ $role->permissions->count() }} permiso(s) · {{ $role->description }}</span></span></label>
            @endforeach
            </div>
            @can('users.access')<button class="btn" type="submit">Guardar roles</button>@endcan
        </fieldset>
    </form>
</div>

<div class="card">
    <h2>Permisos efectivos y excepciones</h2>
    <p class="muted small">Efectivo = permisos de sus roles + excepciones «permitir» − excepciones «denegar». Una denegación siempre gana.</p>
    @php($overrides = $user->permissionOverrides->keyBy(fn ($o) => $o->permission->slug))
    <div style="overflow-x:auto"><table>
        <thead><tr><th>Permiso</th><th>Efectivo</th><th>Excepción</th>@can('users.access')@unless($locked)<th>Cambiar excepción</th>@endunless @endcan</tr></thead>
        <tbody>
        @foreach ($permissions as $module => $group)
            <tr><td colspan="4" class="muted small" style="background:#f8fafd;text-transform:uppercase;letter-spacing:.08em">{{ $module }}</td></tr>
            @foreach ($group as $permission)
                @php($o = $overrides->get($permission->slug))
                <tr>
                    <td>{{ $permission->name }}<div class="mono muted">{{ $permission->slug }}</div></td>
                    <td>@if ($effective->contains($permission->slug))<span class="badge ok">Sí</span>@else<span class="badge off">No</span>@endif</td>
                    <td>@if ($o)<span class="badge {{ $o->effect === 'deny' ? 'bad' : 'ok' }}">{{ $o->effect === 'deny' ? 'Denegar' : 'Permitir' }}</span>
                            <div class="muted small">{{ $o->reason }}</div>@else<span class="muted">—</span>@endif</td>
                    @can('users.access')@unless($locked)
                    <td>
                        <form method="post" action="{{ route('admin.users.override', $user) }}" style="display:flex;gap:6px;flex-wrap:wrap">
                            @csrf @method('PUT')
                            <input type="hidden" name="permission" value="{{ $permission->slug }}">
                            <select name="effect" aria-label="Efecto" style="width:auto">
                                <option value="" @selected(! $o)>Sin excepción</option>
                                <option value="allow" @selected($o?->effect === 'allow')>Permitir</option>
                                <option value="deny" @selected($o?->effect === 'deny')>Denegar</option>
                            </select>
                            <input name="reason" type="text" placeholder="Motivo" required minlength="5" maxlength="500" style="width:180px">
                            <button class="btn sm ghost" type="submit">Aplicar</button>
                        </form>
                    </td>
                    @endunless @endcan
                </tr>
            @endforeach
        @endforeach
        </tbody>
    </table></div>
</div>
@endsection
