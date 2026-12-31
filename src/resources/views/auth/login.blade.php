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
            @if (session('warning'))
                <div class="alert warn" role="alert" style="font-weight:600">🚩 {{ session('warning') }}</div>
            @endif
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
                <label class="small" style="display:flex;gap:6px;align-items:center;margin-top:6px;font-weight:400;cursor:pointer">
                    <input type="checkbox" id="show-password" style="width:auto;margin:0"> Mostrar contraseña
                </label>
            </div>
            <button class="btn" type="submit" style="width:100%;justify-content:center">Entrar</button>
            {{-- 2.49 · acceso facial --}}
            <a class="btn ghost" href="{{ route('login.face') }}" style="width:100%;justify-content:center;margin-top:8px">Entrar con mi rostro</a>
            <p class="muted small" style="margin-top:18px">¿Olvidó su contraseña? Solicite el restablecimiento a la administración.</p>
        </form>
    </div>
</div>
<script>
    document.getElementById('show-password').addEventListener('change', function () {
        document.getElementById('password').type = this.checked ? 'text' : 'password';
    });
</script>
@endsection
