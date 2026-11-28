@extends('layouts.guest')
@section('title', 'Iniciar sesión')
@section('content')
<div class="login">
    <div class="login-box">
        <div class="login-art">
            <img src="{{ asset('img/logo-liven.png') }}" alt="Soluciones Liven">
            <span class="tag">Portal KN</span>
            <h1>Portal interno de empleados</h1>
            <p>Soluciones Liven, S.R.L. · Kamsys Network</p>
        </div>
        <form class="login-form" method="post" action="{{ route('login.attempt') }}" autocomplete="on">
            @csrf
            <img class="login-logo-sm" src="{{ asset('img/logo-liven.png') }}" alt="Soluciones Liven">
            <h2>Iniciar sesión</h2>
            <p class="muted small">Use su usuario del portal o su correo.</p>
            @if ($errors->any())
                <div class="alert bad" role="alert">{{ $errors->first() }}</div>
            @endif
            <div class="field">
                <label for="username">Usuario o correo</label>
                <input id="username" name="username" type="text" value="{{ old('username') }}" required autofocus autocomplete="username" autocapitalize="none" autocorrect="off" spellcheck="false" inputmode="email" maxlength="190">
            </div>
            <div class="field">
                <label for="password">Contraseña</label>
                <input id="password" name="password" type="password" required autocomplete="current-password" maxlength="255">
            </div>
            <button class="btn" type="submit" style="width:100%;justify-content:center">Entrar</button>
            <p class="muted small" style="margin-top:18px">¿Olvidó su contraseña? Solicite el restablecimiento a la administración.</p>
        </form>
    </div>
</div>
@endsection
