@extends('layouts.app')
@section('title', $vehicle->exists ? 'Editar '.$vehicle->plate : 'Nuevo vehículo')
@section('content')
<div class="head"><div><h1>{{ $vehicle->exists ? 'Editar '.$vehicle->code : 'Nuevo vehículo' }}</h1></div>
<a class="btn ghost" href="{{ $vehicle->exists ? route('fleet.show', $vehicle) : route('fleet.index') }}">Volver</a></div>
<div class="card" style="max-width:760px">
    <form method="post" action="{{ $vehicle->exists ? route('fleet.update', $vehicle) : route('fleet.store') }}">
        @csrf @if ($vehicle->exists) @method('put') @endif
        <div class="grid" style="grid-template-columns:1fr 1fr 1fr;gap:10px">
            <div class="field"><label>Tipo</label><select name="kind">@foreach (\App\Models\Vehicle::KINDS as $k => $v)<option value="{{ $k }}" @selected(old('kind', $vehicle->kind) === $k)>{{ $v }}</option>@endforeach</select></div>
            <div class="field"><label>Placa</label><input type="text" name="plate" value="{{ old('plate', $vehicle->plate) }}" required maxlength="20" style="text-transform:uppercase"></div>
            <div class="field"><label>Estado</label><select name="status">@foreach (\App\Models\Vehicle::STATUSES as $k => $v)<option value="{{ $k }}" @selected(old('status', $vehicle->status) === $k)>{{ $v }}</option>@endforeach</select></div>
            <div class="field"><label>Marca</label><input type="text" name="brand" value="{{ old('brand', $vehicle->brand) }}" required maxlength="60"></div>
            <div class="field"><label>Modelo</label><input type="text" name="model" value="{{ old('model', $vehicle->model) }}" maxlength="60"></div>
            <div class="field"><label>Año</label><input type="text" inputmode="numeric" name="year" value="{{ old('year', $vehicle->year) }}"></div>
            <div class="field"><label>Color</label><input type="text" name="color" value="{{ old('color', $vehicle->color) }}" maxlength="40"></div>
            <div class="field"><label>Chasis (VIN)</label><input type="text" name="vin" value="{{ old('vin', $vehicle->vin) }}" maxlength="40"></div>
            <div class="field"><label>Combustible</label><select name="fuel_type">@foreach (\App\Models\Vehicle::FUELS as $k => $v)<option value="{{ $k }}" @selected(old('fuel_type', $vehicle->fuel_type) === $k)>{{ $v }}</option>@endforeach</select></div>
            <div class="field"><label>Kilometraje actual</label><input type="text" inputmode="numeric" name="odometer_km" value="{{ old('odometer_km', $vehicle->odometer_km ?? 0) }}" required></div>
        </div>
        <div class="field"><label>Notas</label><textarea name="notes" rows="2">{{ old('notes', $vehicle->notes) }}</textarea></div>
        <button class="btn" type="submit">Guardar</button>
    </form>
</div>
@endsection
