@extends('layouts.guest')
@section('title', 'Sin permiso')
@section('content')
<div class="login"><div class="card" style="max-width:460px;text-align:center">
    <h1>Sin permiso</h1>
    <p class="muted">{{ $exception->getMessage() ?: 'No tiene permiso para ver esta página.' }}</p>
    <a class="btn" href="{{ url('/') }}">Ir al inicio</a>
</div></div>
@endsection
