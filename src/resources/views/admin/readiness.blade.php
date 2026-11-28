@extends('layouts.app')
@section('title', 'Lista para producción')
@section('content')
@php($bad = collect($items)->where('level', 'bad')->count())
@php($warn = collect($items)->where('level', 'warn')->count())
<div class="head"><div><h1>Lista para producción</h1>
    <p class="muted">Revisión de la configuración y los datos. No cambia nada. También en el servidor: <span class="mono">php artisan portalkn:preflight</span></p></div></div>
<div class="grid g4">
    <div class="card stat"><b style="color:var(--bad)">{{ $bad }}</b><span>Bloquean algo importante</span></div>
    <div class="card stat"><b>{{ $warn }}</b><span>Conviene arreglar</span></div>
    <div class="card stat"><b style="color:var(--ok)">{{ count($items) - $bad - $warn }}</b><span>Correctos</span></div>
</div>
@foreach (collect($items)->groupBy('area') as $area => $rows)
    <div class="card" style="padding:0">
        <h2 style="padding:12px 14px 0">{{ $area }}</h2>
        <table>
            @foreach ($rows as $r)
                <tr>
                    <td style="width:34px">@if ($r['level'] === 'ok')<span class="badge ok">✓</span>@elseif ($r['level'] === 'warn')<span class="badge warn">!</span>@else<span class="badge bad">✕</span>@endif</td>
                    <td style="width:260px"><b>{{ $r['label'] }}</b></td>
                    <td class="small">{{ $r['detail'] }}</td>
                </tr>
            @endforeach
        </table>
    </div>
@endforeach
@endsection
