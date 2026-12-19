@extends('layouts.app')
@section('title', 'Mapa FTTH · importar y ajustes')
@section('content')
<div class="head"><div><h1>Importar y ajustes del mapa</h1><p class="muted">Archivos de Google Earth, capas, centro del mapa y radios de factibilidad.</p></div>
<a class="btn ghost" href="{{ route('ftth.map') }}">Mapa</a></div>

<div class="grid g2">
    <div class="card">
        <h2>Importar de Google Earth</h2>
        <form method="post" action="{{ route('ftth.import.upload') }}" enctype="multipart/form-data">
            @csrf
            <div class="field"><label>Archivo KML o KMZ</label><input type="file" name="file" accept=".kml,.kmz" required></div>
            <button class="btn" type="submit">Leer archivo</button>
        </form>
        <p class="muted small">Primero verá una vista previa por carpeta para elegir qué es cada cosa (NAP, OLT, rutas, zonas…).
            Volver a importar el mismo archivo no duplica: actualiza la ubicación de las NAP/OLT/mufas por su nombre.</p>
        @if (! $zip)<div class="alert warn small">Este servidor no tiene php-zip: los KMZ no se pueden abrir. Use «Guardar como KML» en Google Earth, o instale <span class="mono">php-zip</span>.</div>@endif
    </div>

    <div class="card">
        <h2>Ajustes</h2>
        <form method="post" action="{{ route('ftth.settings.update') }}">
            @csrf @method('put')
            <div class="grid" style="grid-template-columns:1fr 1fr 1fr;gap:10px">
                <div class="field"><label>Centro: latitud</label><input type="text" name="center_lat" value="{{ old('center_lat', $settings->center_lat) }}" required></div>
                <div class="field"><label>Centro: longitud</label><input type="text" name="center_lng" value="{{ old('center_lng', $settings->center_lng) }}" required></div>
                <div class="field"><label>Zoom</label><input type="number" name="zoom" min="3" max="19" value="{{ old('zoom', $settings->zoom) }}" required></div>
            </div>
            <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
                <div class="field"><label>Alcance de una NAP (m)</label><input type="number" name="default_service_radius_m" min="20" max="5000" value="{{ old('default_service_radius_m', $settings->default_service_radius_m) }}" required>
                    <div class="muted small">Distancia máxima de acometida, si la NAP no tiene la suya.</div></div>
                <div class="field"><label>«Red cercana» (m)</label><input type="number" name="nearby_radius_m" min="50" max="10000" value="{{ old('nearby_radius_m', $settings->nearby_radius_m) }}" required>
                    <div class="muted small">Hasta dónde se avisa que hay red cerca.</div></div>
            </div>
            {{-- 2.40 · troncales (feeder): cuántas hay y cuántos hilos tiene cada una --}}
            @php($troncales = $settings->feederList())
            @php($cantidad = (int) old('feeder_count', count($troncales)))
            <fieldset style="border:1px solid var(--line);border-radius:10px;padding:10px;margin:6px 0 12px">
                <legend><b>Troncales (feeder)</b></legend>
                <div class="field" style="max-width:260px"><label>Cantidad de troncales</label>
                    <input type="number" name="feeder_count" id="feeder-count" min="0" max="48" value="{{ $cantidad }}">
                    @error('feeder_count')<div class="alert bad small">{{ $message }}</div>@enderror</div>
                <p class="muted small">Cada tramo de fibra de nivel «Alimentación / transporte» indica a qué troncal pertenece y toma sus hilos.
                    En el mapa, cada hilo se dibuja con su color (código TIA-598: azul, naranja, verde, marrón, gris, blanco, rojo, negro, amarillo, violeta, rosa, aguamarina).</p>
                <table id="feeder-rows" style="max-width:520px"><thead><tr><th>Troncal</th><th>Nombre</th><th>Hilos</th></tr></thead><tbody>
                    @for ($n = 1; $n <= 48; $n++)
                        <tr data-n="{{ $n }}" @if ($n > $cantidad) hidden @endif>
                            <td>{{ $n }}</td>
                            <td><input type="text" name="feeder_name[{{ $n }}]" maxlength="20" value="{{ old('feeder_name.'.$n, $troncales[$n]['name'] ?? 'F'.$n) }}" style="max-width:140px"></td>
                            <td><select name="feeder_strands[{{ $n }}]">@foreach (\App\Models\FtthElement::FIBER_COUNTS as $c)<option value="{{ $c }}" @selected((int) old('feeder_strands.'.$n, $troncales[$n]['strands'] ?? 12) === $c)>{{ $c }}</option>@endforeach</select></td>
                        </tr>
                    @endfor
                </tbody></table>
                <script>
                    (function () {
                        var c = document.getElementById('feeder-count');
                        function show() { var n = Number(c.value) || 0; document.querySelectorAll('#feeder-rows tr[data-n]').forEach(function (r) { r.hidden = Number(r.getAttribute('data-n')) > n; }); }
                        c.addEventListener('input', show);
                    })();
                </script>
            </fieldset>
            <button class="btn" type="submit">Guardar ajustes</button>
        </form>
    </div>
</div>

@php($noPorts = \App\Models\FtthElement::where('type', 'nap')->whereNull('total_ports')->count())
@if ($noPorts)
    <form class="card" method="post" action="{{ route('ftth.settings.ports') }}" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
        @csrf @method('put')
        <div style="flex-basis:100%"><h2 style="margin:0">Hay {{ $noPorts }} NAP sin puertos registrados</h2>
            <p class="muted small" style="margin:4px 0 0">Asígneles de una vez los puertos de su caja típica; luego puede corregir cada una.</p></div>
        <div class="field" style="margin:0"><label>Puertos</label><select name="total_ports">@foreach ([8, 16, 4, 32, 2, 64] as $p)<option value="{{ $p }}">{{ $p }}</option>@endforeach</select></div>
        <div class="field" style="margin:0"><label>De reserva</label><input type="number" name="reserved_ports" min="0" max="8" value="0"></div>
        <div class="field" style="margin:0"><label>Capa</label><select name="ftth_layer_id"><option value="">Todas</option>@foreach ($layers as $l)<option value="{{ $l->id }}">{{ $l->name }}</option>@endforeach</select></div>
        <button class="btn" type="submit">Asignar</button>
    </form>
@endif

<div class="card">
    <h2>Capas</h2>
    <table>
        <tr><th>Nombre</th><th>Color</th><th>Visible</th><th>Elementos</th><th></th></tr>
        @forelse ($layers as $l)
            <tr>
                <td colspan="3">
                    <form method="post" action="{{ route('ftth.layers.update', $l) }}" style="display:flex;gap:8px;align-items:center">
                        @csrf @method('put')
                        <input type="text" name="name" value="{{ $l->name }}" maxlength="160" required style="flex:1">
                        <input type="color" name="color" value="{{ $l->color }}">
                        <label class="small"><input type="checkbox" name="visible" value="1" @checked($l->visible)> visible</label>
                        <button class="btn ghost sm" type="submit">Guardar</button>
                    </form>
                </td>
                <td>{{ $l->elements_count }}</td>
                <td>
                    <form method="post" action="{{ route('ftth.layers.destroy', $l) }}" onsubmit="return confirm(this.with_elements.checked ? '¿Quitar la capa y TODOS sus elementos?' : '¿Quitar la capa? Sus elementos quedan sin capa.')">
                        @csrf @method('delete')
                        <label class="small"><input type="checkbox" name="with_elements" value="1"> con sus elementos</label>
                        <button class="btn ghost sm" type="submit">Quitar</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="5" class="muted">Aún no hay capas.</td></tr>
        @endforelse
    </table>
</div>

@if ($imports->isNotEmpty())
    <div class="card">
        <h2>Importaciones</h2>
        <table>
            <tr><th>Fecha</th><th>Archivo</th><th>Capa</th><th>Nuevos</th><th>Actualizados</th><th>Omitidos</th><th>Por</th></tr>
            @foreach ($imports as $i)
                <tr><td class="small">{{ $i->created_at?->format('d/m/Y H:i') }}</td><td>{{ $i->file_name }}</td><td>{{ $i->layer?->name ?? '—' }}</td>
                    <td>{{ $i->created_count }}</td><td>{{ $i->updated_count }}</td><td>{{ $i->skipped_count }}</td><td class="small">{{ $i->user?->username }}</td></tr>
            @endforeach
        </table>
    </div>
@endif
@endsection
