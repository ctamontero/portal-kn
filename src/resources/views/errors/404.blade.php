@extends('layouts.guest')
@section('title', 'No encontrado')
@section('content')
<div class="login"><div class="card" style="max-width:460px;text-align:center">
    <h1>Página no encontrada</h1><p class="muted">La dirección no existe o fue movida.</p>
    <a class="btn" href="{{ url('/') }}">Ir al inicio</a>
</div></div>
@endsection
