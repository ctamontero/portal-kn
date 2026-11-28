@extends('layouts.app')
@section('title', 'Accesos')
@section('content')
@php($labels = ['login' => 'Entrada', 'logout' => 'Salida', 'failed' => 'Fallido', 'locked' => 'Bloqueado', 'inactive' => 'Usuario inactivo'])
<div class="head"><div><h1>Bitácora de accesos</h1><p class="muted">Entradas, salidas e intentos fallidos.</p></div></div>
<form class="card" method="get" style="display:flex;gap:10px;padding:14px">
    <select name="event" aria-label="Evento" style="max-width:260px">
        <option value="">Todos los eventos</option>
        @foreach ($labels as $value => $text)<option value="{{ $value }}" @selected($event === $value)>{{ $text }}</option>@endforeach
    </select>
    <button class="btn ghost" type="submit">Filtrar</button>
</form>
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <thead><tr><th>Fecha</th><th>Evento</th><th>Usuario / identificador</th><th>IP</th><th>Navegador</th></tr></thead>
        <tbody>
        @forelse ($logs as $log)
            <tr>
                <td class="small" style="white-space:nowrap">{{ $log->created_at?->format('d/m/Y H:i:s') }}</td>
                <td><span @class(['badge', 'ok' => $log->event === 'login', 'bad' => in_array($log->event, ['failed', 'locked', 'inactive'])])>{{ $labels[$log->event] ?? $log->event }}</span></td>
                <td>{{ $log->user?->username ?? $log->identifier }}</td>
                <td class="mono">{{ $log->ip_address }}</td>
                <td class="small muted">{{ \Illuminate\Support\Str::limit((string) $log->user_agent, 70) }}</td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">Sin registros.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $logs->links() }}
@endsection
