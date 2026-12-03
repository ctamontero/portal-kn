@extends('layouts.app')
@section('title', 'Cambiar contraseña')
@section('content')
<div class="head"><div><h1>Cambiar contraseña</h1>
    <p class="muted">Mínimo 10 caracteres, con mayúsculas, minúsculas y números.</p></div></div>
@if ($forced)
    <div class="alert warn">Debe cambiar su contraseña antes de continuar.</div>
@endif
<div class="card" style="max-width:520px">
    <form method="post" action="{{ route('password.update') }}">
        @csrf @method('PUT')
        <div class="field"><label for="current_password">Contraseña actual</label>
            <input id="current_password" name="current_password" type="password" required autocomplete="current-password"></div>
        <div class="field"><label for="password">Nueva contraseña</label>
            <input id="password" name="password" type="password" required autocomplete="new-password"></div>
        <div class="field"><label for="password_confirmation">Repita la nueva contraseña</label>
            <input id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password"></div>
        <label class="small" style="display:flex;gap:6px;align-items:center;margin:-4px 0 12px;cursor:pointer">
            <input type="checkbox" id="show-passwords" style="width:auto;margin:0"> Mostrar contraseñas
        </label>
        <button class="btn" type="submit">Guardar</button>
    </form>
</div>
<script>
    document.getElementById('show-passwords').addEventListener('change', function () {
        var t = this.checked ? 'text' : 'password';
        ['current_password', 'password', 'password_confirmation'].forEach(function (id) { document.getElementById(id).type = t; });
    });
</script>
@endsection
