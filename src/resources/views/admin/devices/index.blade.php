@extends('layouts.app')
@section('title', 'Dispositivos')
@section('content')
<div class="head"><div><h1>Teléfonos de técnicos</h1>
    <p class="muted">Sesiones de la app Android. Revocar desconecta ese teléfono al instante; desactivar al usuario también.</p></div></div>
@unless ($pushEnabled)
    <div class="alert warn">Las notificaciones de órdenes nuevas están apagadas: falta configurar la cuenta de Firebase en el servidor (FIREBASE_CREDENTIALS).</div>
@endunless
<div class="tabs">
    <a href="{{ route('admin.devices.index', ['estado' => 'activos']) }}" @class(['on' => $show === 'activos'])>Conectados</a>
    <a href="{{ route('admin.devices.index', ['estado' => 'todos']) }}" @class(['on' => $show === 'todos'])>Todos</a>
</div>
<div class="card" style="padding:0;overflow-x:auto">
    <table>
        <thead><tr><th>Usuario</th><th>Teléfono</th><th>App</th><th>Último uso</th><th>Avisos</th><th>Estado</th></tr></thead>
        <tbody>
        @forelse ($devices as $d)
            <tr>
                <td>{{ $d->user?->label() }}<div class="mono muted small">{{ $d->user?->username }}</div></td>
                <td>{{ $d->name }}<div class="muted small">conectado {{ $d->created_at->format('d/m/Y') }}</div></td>
                <td class="small">{{ $d->app_version ?? '—' }}</td>
                <td class="small">{{ $d->last_used_at?->diffForHumans() ?? '—' }}<div class="mono muted">{{ $d->last_ip }}</div></td>
                <td>@if ($d->fcm_token)<span class="badge ok">Sí</span>@else<span class="badge off">No</span>@endif</td>
                <td>
                    @if ($d->isActive())
                        @can('users.manage')
                            <form method="post" action="{{ route('admin.devices.revoke', $d) }}" style="display:flex;gap:6px">
                                @csrf @method('PUT')
                                <input name="reason" type="text" placeholder="Motivo" required minlength="5" maxlength="500" style="width:150px">
                                <button class="btn danger sm" type="submit">Revocar</button>
                            </form>
                        @else
                            <span class="badge ok">Conectado</span>
                        @endcan
                    @else
                        <span class="badge off">Revocado {{ $d->revoked_at->format('d/m/Y') }}</span>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="muted">Ningún teléfono conectado todavía.</td></tr>
        @endforelse
        </tbody>
    </table>
</div>
{{ $devices->links() }}
@endsection
