@extends('layouts.app')
@section('title', 'Nuevo empleado')
@section('content')
<div class="head"><div><h1>Nuevo empleado</h1><p class="muted">Ficha operativa. Los datos de nómina se registran en el SICF.</p></div>
    <a class="btn ghost" href="{{ route('people.employees.index') }}">Volver</a></div>
<form class="card" method="post" action="{{ route('people.employees.store') }}" style="max-width:860px">
    @csrf
    @include('people.employees._form', ['personal' => auth()->user()->hasPermission('employees.view_personal')])
    <button class="btn" type="submit">Registrar empleado</button>
</form>
@endsection
