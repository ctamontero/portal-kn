@extends('layouts.app')
@section('title', 'Expediente técnico FTTH')
@section('content')
@php($F = \App\Domain\Ftth\TechnicalDossier::FIELDS)
<div class="head"><div><h1>Expediente técnico de la red FTTH</h1>
    <p class="muted">Ordenado según la «Información técnica» de las guías de la Dirección de Autorizaciones del INDOTEL. Sale un ZIP con la memoria en PDF, el despliegue en KML y el inventario y los tramos en CSV.</p></div>
<div style="display:flex;gap:8px"><a class="btn ghost" href="{{ route('ftth.map') }}">Mapa</a>
    <a class="btn" href="{{ route('ftth.dossier.download') }}" @if (! $zip) aria-disabled="true" @endif>Descargar expediente (ZIP)</a></div></div>

<div class="grid g4">
    <div class="card stat"><b>{{ $counts['olt'] ?? 0 }}</b><span>OLT (cabecera)</span></div>
    <div class="card stat"><b>{{ ($counts['distribucion'] ?? 0) + ($counts['mufa'] ?? 0) }}</b><span>Cajas de distribución y empalme</span></div>
    <div class="card stat"><b>{{ $summary['naps'] }}</b><span>NAP · {{ $summary['ports'] }} puertos</span></div>
    <div class="card stat"><b>{{ number_format($summary['cable_m'] / 1000, 2) }} km</b><span>de cable · {{ number_format($summary['fiber_km'], 1) }} km de fibra</span></div>
</div>

<div class="card" style="padding:0">
    <h2 style="padding:12px 14px 0">Planta externa por nivel</h2>
    <table>
        <tr><th>Nivel</th><th>Tramos</th><th>Medido</th><th>Reserva</th><th>Cable</th><th>Fibra (km)</th><th>Cajas</th></tr>
        @foreach ($summary['levels'] as $lv => $r)
            @continue(! $r['spans'] && ! $r['boxes'])
            <tr><td>{{ \App\Models\FtthElement::LEVELS[$lv] ?? 'Sin nivel asignado' }}</td><td>{{ $r['spans'] }}</td><td>{{ number_format($r['measured_m']) }} m</td>
                <td>{{ number_format($r['slack_m']) }} m</td><td><b>{{ number_format($r['cable_m']) }} m</b></td><td>{{ number_format($r['fiber_km'], 2) }}</td>
                <td class="small">{{ collect($r['boxes'])->map(fn ($n, $t) => $n.' '.(\App\Models\FtthElement::TYPES[$t] ?? $t))->implode(', ') ?: '—' }}</td></tr>
        @endforeach
    </table>
    <p class="small muted" style="padding:0 14px 12px">El largo de cada tramo se mide sobre su trazado en el mapa; se le suma la reserva (cocas). Fibra = metros de cable × hilos. Complete el nivel, los hilos, la marca y el modelo en cada elemento (Editar → Datos técnicos).</p>
</div>

<form class="card" method="post" action="{{ route('ftth.dossier.save') }}">
    @csrf @method('put')
    <h2>Datos del expediente</h2>
    <div class="grid" style="grid-template-columns:1fr 1fr;gap:10px">
        @foreach (['request_type', 'service', 'province', 'municipality', 'engineer', 'engineer_id', 'contact'] as $k)
            <div class="field"><label>{{ $F[$k] }}</label><input name="{{ $k }}" value="{{ old($k, $data[$k]) }}" maxlength="4000"></div>
        @endforeach
        <div class="field"><label>{{ $F['start_date'] }}</label><input type="date" name="start_date" value="{{ old('start_date', $data['start_date']) }}"></div>
    </div>
    <div class="field"><label>{{ $F['districts'] }} <span class="muted small">(según la División Territorial de la ONE)</span></label><textarea name="districts" rows="2">{{ old('districts', $data['districts']) }}</textarea></div>
    <div class="field"><label>{{ $F['description'] }}</label><textarea name="description" rows="5" placeholder="Si lo deja vacío se usa un texto general de red FTTH/GPON.">{{ old('description', $data['description']) }}</textarea></div>
    <div class="field"><label>{{ $F['inside_plant'] }}</label><textarea name="inside_plant" rows="3" placeholder="OLT, tarjetas PON, routers, sistema de energía y respaldo, enlaces de subida…">{{ old('inside_plant', $data['inside_plant']) }}</textarea></div>
    <button class="btn" type="submit">Guardar</button>
    <p class="small muted" style="margin-top:10px">El portal arma la parte técnica. Las fichas del fabricante, el formulario del INDOTEL, los documentos legales y la firma del responsable se adjuntan aparte (lo indica el LEAME del ZIP). Verifique la guía vigente en indotel.gob.do para su tipo de autorización.</p>
</form>
@endsection
