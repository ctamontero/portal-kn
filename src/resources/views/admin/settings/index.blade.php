@extends('layouts.app')
@section('title', 'Configuraciones')
@section('content')
<div class="head"><div><h1>Configuraciones</h1><p class="muted">Todo lo que se configura en el portal, en un solo lugar. Cada sección la ve solo quien tiene su permiso.</p></div></div>
<div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(250px,1fr))">
    @foreach ($sections as $s)
        <a class="card" href="{{ route($s[0]) }}" style="text-decoration:none;color:inherit;display:block">
            <h2 style="margin:0 0 4px">{{ $s[1] }}</h2>
            <p class="muted small" style="margin:0">{{ $s[2] }}</p>
        </a>
    @endforeach
</div>
@endsection
