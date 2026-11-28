@extends('layouts.app')
@section('title', 'DomISP')
@section('content')
<div class="head"><div><h1>Integración con DomISP</h1>
    <p class="muted">Los tickets nacen en DomISP; el portal los trae cada 5 minutos y cierra los de soporte al completarlos.</p></div></div>

<div class="grid g2" style="align-items:start">
    <form class="card" method="post" action="{{ route('integrations.domisp.update') }}">
        @csrf @method('PUT')
        <h2>Conexión</h2>
        <label class="check"><input type="hidden" name="enabled" value="0"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $settings->is_enabled))> Conexión activa</label>
        <div class="field"><label for="base_url">URL de la API</label>
            <input id="base_url" name="base_url" type="url" value="{{ old('base_url', $settings->option('base_url')) }}" placeholder="https://…/api.php" maxlength="255"></div>
        <div class="field"><label for="api_key">API Key</label>
            <input id="api_key" name="api_key" type="password" autocomplete="new-password" placeholder="{{ $settings->maskedSecret() ? 'Guardada ('.$settings->maskedSecret().'). Déjelo vacío para conservarla.' : 'Pegue la clave aquí' }}" maxlength="255">
            <div class="muted small">Se guarda cifrada en el servidor y nunca se vuelve a mostrar.</div></div>
        <div class="grid g2">
            <div class="field"><label for="timeout">Tiempo de espera (s)</label><input id="timeout" name="timeout" type="text" inputmode="numeric" value="{{ old('timeout', $settings->option('timeout', 20)) }}"></div>
            <div class="field"><label for="import_limit">Tickets por consulta</label><input id="import_limit" name="import_limit" type="text" inputmode="numeric" value="{{ old('import_limit', $settings->option('import_limit', 100)) }}"></div>
        </div>
        <label class="check"><input type="hidden" name="close_remote" value="0"><input type="checkbox" name="close_remote" value="1" @checked(old('close_remote', $settings->option('close_remote', true)))> Cerrar el ticket en DomISP al completar la orden</label>

        <h2 style="margin-top:18px">Tipos de orden</h2>
        <table>
            <thead><tr><th>Tipo</th><th>Tipo en DomISP</th><th>Plazo (h)</th><th>Activo</th></tr></thead>
            @foreach ($types as $t)
                <tr>
                    <td>{{ $t->name }}@if ($t->domisp_closable)<div class="muted small">Se cierra en DomISP</div>@endif</td>
                    <td><input name="types[{{ $t->id }}][domisp_type]" type="text" value="{{ old("types.{$t->id}.domisp_type", $t->domisp_type) }}" maxlength="40" style="width:130px"></td>
                    <td><input name="types[{{ $t->id }}][sla_hours]" type="text" inputmode="numeric" value="{{ old("types.{$t->id}.sla_hours", intdiv($t->sla_minutes, 60)) }}" style="width:70px"></td>
                    <td><input type="hidden" name="types[{{ $t->id }}][is_active]" value="0"><input type="checkbox" name="types[{{ $t->id }}][is_active]" value="1" @checked($t->is_active) aria-label="Activo"></td>
                </tr>
            @endforeach
        </table>
        <p class="muted small">El portal anterior importaba solo «repair». Si DomISP no reconoce «installation», «Probar conexión» lo dirá; deje el campo vacío para no importar ese tipo.</p>
        <button class="btn" type="submit">Guardar</button>
    </form>

    <div>
        <div class="card">
            <h2>Prueba</h2>
            <form method="post" action="{{ route('integrations.domisp.test') }}" style="display:inline">@csrf<button class="btn ghost" type="submit" @disabled(! $settings->is_enabled)>Probar conexión</button></form>
            <form method="post" action="{{ route('orders.sync') }}" style="display:inline">@csrf<button class="btn ghost" type="submit" @disabled(! $settings->is_enabled)>Sincronizar ahora</button></form>
            <h3 class="small muted" style="text-transform:uppercase;letter-spacing:.08em;margin-top:16px">Últimas sincronizaciones</h3>
            <table class="small">
                @forelse ($runs as $r)
                    <tr><td style="white-space:nowrap">{{ $r->started_at->format('d/m H:i') }}</td><td>{{ $r->trigger === 'manual' ? 'manual' : 'automática' }}</td>
                        <td>{{ $r->imported }} nuevas · {{ $r->updated }} act.@if ($r->errors) · <span style="color:var(--bad)">{{ $r->errors }} error(es)</span>@endif
                            <div class="muted">{{ \Illuminate\Support\Str::limit((string) $r->message, 140) }}</div></td></tr>
                @empty
                    <tr><td class="muted">Todavía no hay sincronizaciones.</td></tr>
                @endforelse
            </table>
        </div>

        <div class="card">
            <h2>Personal: portal ↔ DomISP</h2>
            <p class="muted small" style="margin-top:0">Para cerrar un ticket, DomISP pide quién lo cerró. Enlace cada técnico con su usuario de DomISP.
                Si un ticket llega asignado en DomISP a alguien enlazado, el portal lo asigna solo.</p>
            @if ($staff === null)
                <a class="btn ghost" href="{{ route('integrations.domisp', ['personal' => 1]) }}" @class(['disabled' => ! $settings->is_enabled])>Cargar personal de DomISP</a>
                @if ($staffError === null && ! $settings->is_enabled)<p class="muted small">Active la conexión primero.</p>@endif
            @endif
            @if ($staffError)<div class="alert bad">{{ $staffError }}</div>@endif
            @if ($staff !== null)
                <form method="post" action="{{ route('integrations.domisp.staff') }}">
                    @csrf @method('PUT')
                    <table>
                        @foreach ($employees as $e)
                            <tr><td>{{ $e->fullName() }}<div class="muted small">{{ $e->position_title }}</div></td>
                                <td>
                                    <select name="map[{{ $e->id }}][staff_id]" aria-label="Usuario de DomISP" onchange="this.form.elements['map[{{ $e->id }}][staff_name]'].value=this.options[this.selectedIndex].dataset.name||''">
                                        <option value="">— sin enlazar —</option>
                                        @foreach ($staff as $s)<option value="{{ $s['id'] }}" data-name="{{ $s['name'] }}" @selected($e->domisp_staff_id === $s['id'])>{{ $s['name'] }}{{ $s['role'] ? ' · '.$s['role'] : '' }} (#{{ $s['id'] }})</option>@endforeach
                                    </select>
                                    <input type="hidden" name="map[{{ $e->id }}][staff_name]" value="{{ $e->domisp_staff_name }}">
                                </td></tr>
                        @endforeach
                    </table>
                    <button class="btn" type="submit">Guardar enlaces</button>
                </form>
            @else
                <table class="small" style="margin-top:10px">
                    @foreach ($employees->whereNotNull('domisp_staff_id') as $e)<tr><td>{{ $e->fullName() }}</td><td>{{ $e->domisp_staff_name ?? '#'.$e->domisp_staff_id }}</td></tr>@endforeach
                </table>
            @endif
        </div>
    </div>
</div>
@endsection
