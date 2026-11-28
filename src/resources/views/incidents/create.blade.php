@extends('layouts.app')
@section('title', 'Reportar incidente')
@section('content')
<div class="head"><div><h1>Reportar incidente</h1><p class="muted"><a href="{{ route('incidents.mine') }}">← Mis reportes</a></p></div></div>
<div class="card" style="max-width:720px">
    <form method="post" action="{{ route('incidents.store') }}" enctype="multipart/form-data" data-gps>
        @csrf
        <div class="field"><label>Tipo</label>
            @foreach (\App\Models\IncidentReport::TYPES as $k => $v)
                <label class="check"><input type="radio" name="type" value="{{ $k }}" required @checked(old('type') === $k)> {{ $v }}
                    <span class="muted small">— {{ ['averia' => 'equipo, vehículo, herramienta o red dañada', 'accidente' => 'lesión o daño; se avisa de inmediato a gerencia', 'personal' => 'solo lo ve la gerencia', 'general' => 'cualquier otro asunto'][$k] }}</span></label>
            @endforeach
        </div>
        <div class="field"><label for="title">Título</label><input type="text" id="title" name="title" value="{{ old('title') }}" required maxlength="150" placeholder="Ej.: Se rompió la escalera del vehículo 2"></div>
        <div class="field"><label for="description">Qué pasó</label><textarea id="description" name="description" rows="5" required minlength="5" maxlength="5000">{{ old('description') }}</textarea></div>
        <div class="field"><label for="occurred_at">Cuándo ocurrió</label><input type="datetime-local" id="occurred_at" name="occurred_at" value="{{ old('occurred_at', now()->format('Y-m-d\TH:i')) }}" max="{{ now()->format('Y-m-d\TH:i') }}"></div>
        @include('incidents._files_input')
        <button class="btn" type="submit">Enviar reporte</button>
    </form>
</div>
<script>
/* Agrega la ubicación del teléfono al reporte (si el navegador la da) y evita el doble envío. */
document.querySelectorAll('form[data-gps]').forEach(function (form) {
  form.addEventListener('submit', function (ev) {
    if (form.dataset.sent) { ev.preventDefault(); return; }
    var b = form.querySelector('button[type=submit]');
    var go = function () { form.dataset.sent = '1'; if (b) { b.disabled = true; b.textContent = 'Enviando… (los videos pueden tardar)'; } HTMLFormElement.prototype.submit.call(form); };
    if (!navigator.geolocation || !form.checkValidity()) return;
    ev.preventDefault();
    if (b) { b.disabled = true; b.textContent = 'Obteniendo ubicación…'; }
    var add = function (n, v) { var i = document.createElement('input'); i.type = 'hidden'; i.name = n; i.value = v; form.appendChild(i); };
    navigator.geolocation.getCurrentPosition(function (p) {
      add('gps_lat', p.coords.latitude); add('gps_lng', p.coords.longitude); add('gps_acc', Math.round(p.coords.accuracy || 0)); go();
    }, go, { enableHighAccuracy: true, timeout: 8000, maximumAge: 60000 });
  });
});
</script>
@endsection
