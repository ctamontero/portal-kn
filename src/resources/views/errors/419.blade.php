@extends('layouts.guest')
@section('title', 'Sesión expirada')
@section('content')
<div class="login"><div class="card" style="max-width:460px;text-align:center">
    <h1>La página expiró</h1><p class="muted">Por seguridad, vuelva a cargar la página e intente de nuevo.</p>
    <a class="btn" href="{{ url('/') }}">Volver</a>
</div></div>
@endsection
