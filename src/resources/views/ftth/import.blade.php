@extends('layouts.app')
@section('title', 'Importar '.$file)
@section('content')
<div class="head"><div><h1>Vista previa: {{ $file }}</h1><p class="muted">{{ number_format($total) }} elementos en {{ count($groups) }} grupos. Revise qué es cada grupo antes de importar.</p></div>
<a class="btn ghost" href="{{ route('ftth.settings') }}">Volver</a></div>

<form method="post" action="{{ route('ftth.import.confirm', $token) }}">
    @csrf
    <div class="card">
        <div class="grid" style="grid-template-columns:2fr 1fr;gap:10px">
            <div class="field"><label>Capa</label><input type="text" name="layer" list="ftth-layer-names" value="{{ pathinfo($file, PATHINFO_FILENAME) }}" maxlength="160">
                <datalist id="ftth-layer-names">@foreach ($layers as $n)<option value="{{ $n }}">@endforeach</datalist>
                <div class="muted small">Si la capa ya existe, los elementos se agregan a ella.</div></div>
            <div class="field"><label>Color de la capa</label><input type="color" name="color" value="#008dd4"></div>
        </div>
    </div>
    <div class="card" style="padding:0">
        <table>
            <tr><th>Carpeta</th><th>Forma</th><th>Cantidad</th><th>Ejemplos</th><th>Importar como</th></tr>
            @foreach ($groups as $g)
                <tr>
                    <td>{{ $g['folder'] }}</td>
                    <td class="small">{{ ['Point' => 'Puntos', 'LineString' => 'Líneas', 'Polygon' => 'Polígonos'][$g['g']] }}</td>
                    <td>{{ $g['count'] }}</td>
                    <td class="small muted">{{ implode(', ', $g['examples']) }}</td>
                    <td><select name="types[{{ $g['key'] }}]">
                        @foreach (\App\Domain\Ftth\KmlImporter::typesFor($g['g']) as $t)<option value="{{ $t }}" @selected($g['type'] === $t)>{{ \App\Models\FtthElement::TYPES[$t] }}</option>@endforeach
                        <option value="skip">No importar</option>
                    </select></td>
                </tr>
            @endforeach
        </table>
    </div>
    <div style="display:flex;gap:8px">
        <button class="btn" type="submit">Importar</button>
        <button class="btn ghost" type="submit" name="discard" value="1" formnovalidate>Descartar</button>
    </div>
    <p class="muted small">Los puertos de las NAP se toman del nombre o la descripción cuando dicen, por ejemplo, «16 puertos» o «1x16». Lo demás se completa luego en cada NAP.</p>
</form>
@endsection
