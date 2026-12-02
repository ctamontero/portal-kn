@extends('layouts.app')
@section('title', $info[0].' · KB')
@section('content')
@include('kb._style')
<div class="head"><div><p class="small muted" style="margin:0"><a href="{{ route('kb.index') }}">KB</a> › {{ $info[0] }}</p>
    <h1>{{ $info[2] }} {{ $info[0] }}</h1><p class="muted">{{ $info[1] }}</p></div>
@if ($canManage)<a class="btn" href="{{ route('kb.create', ['seccion' => $key]) }}">+ Nueva guía</a>@endif</div>

<div class="kb-list">
@forelse ($docs as $d)
    @include('kb._item', ['d' => $d])
@empty
    <div class="card muted">Todavía no hay recursos en esta sección.</div>
@endforelse
</div>
@endsection
