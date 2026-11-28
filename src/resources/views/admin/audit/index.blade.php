@extends('layouts.app')
@section('title', 'Auditoría')
@section('content')
<div class="head"><div><h1>Auditoría</h1><p class="muted">Registro inalterable de cambios. No se puede editar ni borrar.</p></div></div>
<form class="card" method="get" style="display:flex;gap:10px;padding:14px">
    <input type="search" name="action" value="{{ $action }}" placeholder="Filtrar por acción (p. ej. users.)" aria-label="Acción">
    <button class="btn ghost" type="submit">Filtrar</button>
</form>
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <thead><tr><th>Fecha</th><th>Quién</th><th>Acción</th><th>Sobre</th><th>Detalle</th></tr></thead>
        <tbody>
        @forelse ($logs as $log)
            <tr>
                <td class="small" style="white-space:nowrap">{{ $log->created_at?->format('d/m/Y H:i:s') }}</td>
                <td>{{ $log->actor?->username ?? 'sistema' }}<div class="muted small">{{ $log->ip_address }}</div></td>
                <td class="mono">{{ $log->action }}</td>
                <td class="small">{{ class_basename((string) $log->entity_type) }} {{ $log->entity_id }}</td>
                <td class="small">
                    @if ($log->reason)<div><b>Motivo:</b> {{ $log->reason }}</div>@endif
                    @if ($log->before)<div class="mono muted">antes: {{ \Illuminate\Support\Str::limit(json_encode($log->before, JSON_UNESCAPED_UNICODE), 220) }}</div>@endif
                    @if ($log->after)<div class="mono">después: {{ \Illuminate\Support\Str::limit(json_encode($log->after, JSON_UNESCAPED_UNICODE), 220) }}</div>@endif
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">Sin registros.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $logs->links() }}
@endsection
