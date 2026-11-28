@extends('layouts.app')
@section('title', 'Configuración de asistencia')
@section('content')
<div class="head"><div><h1>Asistencia · Configuración y reloj</h1><p class="muted">Todos marcan solo en la oficina: por GPS dentro del radio, o desde una red de la oficina (portal web).</p></div></div>
@include('attendance._tabs')
<div class="grid g2">
    <div class="card">
        <h2>Oficina</h2>
        @if (! $settings->hasLocation())<div class="alert warn">Falta la ubicación de la oficina: nadie puede marcar por GPS hasta configurarla.</div>@endif
        <form method="post" action="{{ route('attendance.settings.update') }}" id="office">
            @csrf @method('put')
            <div class="field"><label for="office_name">Nombre</label><input type="text" id="office_name" name="office_name" value="{{ old('office_name', $settings->office_name) }}" required></div>
            <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
                <div class="field"><label for="latitude">Latitud</label><input type="text" id="latitude" name="latitude" value="{{ old('latitude', $settings->latitude) }}" placeholder="18.4500000"></div>
                <div class="field"><label for="longitude">Longitud</label><input type="text" id="longitude" name="longitude" value="{{ old('longitude', $settings->longitude) }}" placeholder="-69.6400000"></div>
            </div>
            <p class="small"><button class="btn ghost sm" type="button" id="here">📍 Usar mi ubicación actual</button> <span class="muted">Hágalo con el teléfono estando dentro de la oficina.</span> <span id="here-msg" class="muted"></span></p>
            <div class="grid" style="grid-template-columns:1fr 1fr 1fr;gap:10px">
                <div class="field"><label for="radius_m">Radio (m)</label><input type="text" inputmode="numeric" id="radius_m" name="radius_m" value="{{ old('radius_m', $settings->radius_m) }}"></div>
                <div class="field"><label for="max_accuracy_m">Precisión GPS máx. (m)</label><input type="text" inputmode="numeric" id="max_accuracy_m" name="max_accuracy_m" value="{{ old('max_accuracy_m', $settings->max_accuracy_m) }}"></div>
                <div class="field"><label for="tolerance_minutes">Tolerancia (min)</label><input type="text" inputmode="numeric" id="tolerance_minutes" name="tolerance_minutes" value="{{ old('tolerance_minutes', $settings->tolerance_minutes) }}"></div>
            </div>
            <div class="field"><label for="office_networks">Redes de la oficina (para marcar desde las computadoras)</label>
                <textarea id="office_networks" name="office_networks" rows="2" placeholder="192.168.10.0/24">{{ old('office_networks', $settings->office_networks) }}</textarea>
                <p class="muted small" style="margin:4px 0 0">Una o varias, separadas por comas. Su IP ahora: <b class="mono">{{ request()->ip() }}</b>. No ponga redes de Tailscale ni de técnicos.</p></div>
            <button class="btn" type="submit">Guardar</button>
        </form>
    </div>
    <div class="card">
        <h2>Reloj biométrico</h2>
        <p class="muted small">Exporte las marcas del reloj (archivo <b>attlog</b> de ZKTeco o CSV/TXT con «código, fecha y hora») e impórtelas aquí. Cada empleado necesita su código del reloj (tabla de abajo). Las marcas repetidas se ignoran.</p>
        <form method="post" action="{{ route('attendance.clock.update') }}" style="margin-bottom:12px">
            @csrf @method('put')
            <p class="small"><b>Halar por la red</b> (ZKTeco, puerto 4370): la secretaría hala los ponches desde <b>Caja → Abrir turno</b>. Solo se leen las marcas; no se borra nada del reloj.</p>
            <div class="grid" style="grid-template-columns:2fr 1fr 1fr 1fr;gap:10px">
                <div class="field"><label for="clock_ip">IP del ponchador</label><input type="text" id="clock_ip" name="clock_ip" value="{{ old('clock_ip', $settings->clock_ip) }}" placeholder="192.168.25.201"></div>
                <div class="field"><label for="clock_port">Puerto</label><input type="text" inputmode="numeric" id="clock_port" name="clock_port" value="{{ old('clock_port', $settings->clock_port ?: 4370) }}"></div>
                <div class="field"><label for="clock_protocol">Protocolo</label><select id="clock_protocol" name="clock_protocol"><option value="udp" @selected(old('clock_protocol', $settings->clock_protocol) !== 'tcp')>UDP</option><option value="tcp" @selected(old('clock_protocol', $settings->clock_protocol) === 'tcp')>TCP</option></select></div>
                <div class="field"><label for="clock_comm_key">Clave (si tiene)</label><input type="text" inputmode="numeric" id="clock_comm_key" name="clock_comm_key" value="{{ old('clock_comm_key', $settings->clock_comm_key) }}" placeholder="0"></div>
            </div>
            <button class="btn ghost sm" type="submit">Guardar ponchador</button>
        </form>
        <p class="small"><b>O con el archivo</b> exportado del reloj:</p>
        <form method="post" action="{{ route('attendance.import') }}" enctype="multipart/form-data">
            @csrf
            <div class="field"><input type="file" name="file" accept=".txt,.csv,.dat,.log" required></div>
            <button class="btn" type="submit">Importar</button>
        </form>
        @if ($imports->isNotEmpty())
            <table style="margin-top:12px">
                <tr><th>Fecha</th><th>Archivo</th><th>Importadas</th><th>Repetidas</th><th>Sin empleado</th></tr>
                @foreach ($imports as $i)
                    <tr><td class="small">{{ $i->created_at->format('d/m H:i') }}</td><td class="small">{{ $i->file_name }}</td><td>{{ $i->imported }}</td><td>{{ $i->duplicates }}</td>
                        <td class="small">{{ $i->unknown_codes ? implode(', ', array_keys($i->unknown_codes)) : '—' }}</td></tr>
                @endforeach
            </table>
        @endif
    </div>
</div>

<div class="card">
    <h2>Empleados: horario y código del reloj</h2>
    <form method="post" action="{{ route('attendance.employees.update') }}">
        @csrf @method('put')
        <table>
            <tr><th>Empleado</th><th>Horario</th><th>Código en el reloj</th></tr>
            @foreach ($employees as $e)
                <tr>
                    <td>{{ $e->fullName() }} <span class="muted small">{{ $e->position_title }}</span></td>
                    <td><select name="employees[{{ $e->id }}][work_schedule_id]">
                        <option value="">Por omisión</option>
                        @foreach ($schedules as $sc)<option value="{{ $sc->id }}" @selected($e->work_schedule_id === $sc->id)>{{ $sc->name }}</option>@endforeach
                    </select></td>
                    <td><input type="text" name="employees[{{ $e->id }}][attendance_code]" value="{{ $e->attendance_code }}" maxlength="20" style="max-width:140px"></td>
                </tr>
            @endforeach
        </table>
        <button class="btn" type="submit" style="margin-top:10px">Guardar empleados</button>
    </form>
</div>

<div class="grid g2">
    <div>
        @foreach ($schedules->push(new \App\Models\WorkSchedule(['name' => '', 'days' => []])) as $sc)
            <div class="card">
                <h2>{{ $sc->exists ? 'Horario: '.$sc->name : 'Nuevo horario' }} @if ($sc->is_default)<span class="badge ok">por omisión</span>@endif</h2>
                <form method="post" action="{{ $sc->exists ? route('attendance.schedules.update', $sc) : route('attendance.schedules.store') }}">
                    @csrf @if ($sc->exists) @method('put') @endif
                    <div class="field"><label>Nombre</label><input type="text" name="name" value="{{ $sc->name }}" required maxlength="80"></div>
                    <table>
                        @foreach (\App\Models\WorkSchedule::DAY_NAMES as $k => $n)
                            <tr><td>{{ $n }}</td>
                                <td><input type="time" name="days[{{ $k }}][start]" value="{{ $sc->days[(string) $k]['start'] ?? '' }}"></td>
                                <td><input type="time" name="days[{{ $k }}][end]" value="{{ $sc->days[(string) $k]['end'] ?? '' }}"></td></tr>
                        @endforeach
                    </table>
                    <p class="muted small">Deje vacío un día libre.</p>
                    <label class="check"><input type="checkbox" name="is_default" value="1" @checked($sc->is_default)> Horario por omisión</label>
                    <button class="btn" type="submit" style="margin-top:8px">{{ $sc->exists ? 'Guardar horario' : 'Crear horario' }}</button>
                </form>
            </div>
        @endforeach
    </div>
    <div class="card">
        <h2>Feriados y días no laborables</h2>
        <form method="post" action="{{ route('attendance.holidays.store') }}" class="grid" style="grid-template-columns:160px 1fr auto;gap:8px;align-items:end">
            @csrf
            <div><label>Fecha</label><input type="date" name="date" required></div>
            <div><label>Nombre</label><input type="text" name="name" required maxlength="120"></div>
            <button class="btn" type="submit">Agregar</button>
        </form>
        <table style="margin-top:12px">
            @forelse ($holidays as $h)
                <tr><td>{{ $h->date->format('d/m/Y') }}</td><td>{{ $h->name }}</td>
                    <td><form method="post" action="{{ route('attendance.holidays.destroy', $h) }}" onsubmit="return confirm('¿Quitar este feriado?')">@csrf @method('delete')<button class="btn ghost sm" type="submit">Quitar</button></form></td></tr>
            @empty
                <tr><td class="muted">Sin feriados registrados para este año.</td></tr>
            @endforelse
        </table>
    </div>
</div>
<script>
document.getElementById('here').addEventListener('click', function () {
  var msg = document.getElementById('here-msg');
  if (!navigator.geolocation) { msg.textContent = 'Este navegador no da ubicación.'; return; }
  msg.textContent = 'Obteniendo…';
  navigator.geolocation.getCurrentPosition(function (p) {
    document.getElementById('latitude').value = p.coords.latitude.toFixed(7);
    document.getElementById('longitude').value = p.coords.longitude.toFixed(7);
    msg.textContent = 'Listo (±' + Math.round(p.coords.accuracy) + ' m). Pulse Guardar.';
  }, function (e) { msg.textContent = 'No se pudo: ' + e.message; }, { enableHighAccuracy: true, timeout: 15000 });
});
</script>
@endsection
