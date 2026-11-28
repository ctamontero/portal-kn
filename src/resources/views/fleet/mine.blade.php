@extends('layouts.app')
@section('title', 'Mi vehículo')
@section('content')
<div class="head"><div><h1>Mi vehículo</h1><p class="muted">Registre cada carga de combustible y haga la inspección antes de salir.</p></div></div>
@if (! $vehicle)
    <div class="card muted">No tiene un vehículo asignado.</div>
@else
    <div class="card">
        <h2>{{ $vehicle->plate }} · {{ $vehicle->brand }} {{ $vehicle->model }}</h2>
        <p class="muted" style="margin-top:0">{{ $vehicle->kindLabel() }} · {{ number_format($vehicle->odometer_km) }} km · {{ $vehicle->statusLabel() }}</p>
        @foreach ($vehicle->plans->where('active', true) as $p)
            @php($st = $p->state($vehicle->odometer_km))
            @if ($st !== 'ok')<div class="small"><span class="badge {{ $st === 'overdue' ? 'bad' : 'warn' }}">{{ $st === 'overdue' ? 'Vencido' : 'Pronto' }}</span> {{ $p->name }} · {{ $p->dueText() }}</div>@endif
        @endforeach
        @foreach ($vehicle->documents as $d)
            @if (in_array($d->state(), ['expired', 'soon'], true))<div class="small"><span class="badge {{ $d->state() === 'expired' ? 'bad' : 'warn' }}">{{ $d->typeLabel() }}</span> vence {{ $d->expires_at->format('d/m/Y') }}</div>@endif
        @endforeach
    </div>
    <div class="grid g2">
        <div class="card">
            <h2>Inspección de hoy @if ($inspectedToday)<span class="badge ok">hecha</span>@endif</h2>
            <form method="post" action="{{ route('account.vehicle.inspect') }}" enctype="multipart/form-data">
                @csrf
                <div class="field"><label>Kilometraje</label><input type="text" inputmode="numeric" name="odometer_km" value="{{ old('odometer_km', $vehicle->odometer_km) }}" required></div>
                <table>
                    @foreach (\App\Models\VehicleInspection::ITEMS as $k => $label)
                        <tr><td>{{ $label }}</td>
                            @foreach (['ok' => 'Bien', 'falla' => 'Falla', 'na' => 'N/A'] as $val => $txt)
                                <td><label class="check"><input type="radio" name="items[{{ $k }}]" value="{{ $val }}" required @checked(old('items.'.$k, 'ok') === $val)> {{ $txt }}</label></td>
                            @endforeach
                        </tr>
                    @endforeach
                </table>
                <div class="field"><label>Observaciones (obligatorio si hay falla)</label><textarea name="notes" rows="2">{{ old('notes') }}</textarea></div>
                <div class="field"><label>Fotos (opcional)</label><input type="file" name="photos[]" accept="image/*" capture="environment" multiple></div>
                <button class="btn" type="submit">Guardar inspección</button>
            </form>
        </div>
        <div class="card">
            <h2>Cargar combustible</h2>
            @include('fleet._fuel_form', ['action' => route('account.vehicle.fuel')])
            @if ($fuel->isNotEmpty())
                <table style="margin-top:14px">
                    <tr><th>Fecha</th><th>Galones</th><th>Monto</th><th>Km</th><th>Estado</th></tr>
                    @foreach ($fuel as $f)
                        <tr><td>{{ $f->loaded_at->format('d/m H:i') }}</td><td>{{ (float) $f->gallons }}</td><td>{{ number_format($f->amount, 2) }}</td><td>{{ number_format($f->odometer_km) }}</td>
                            <td><span class="badge {{ $f->badge() }}">{{ $f->statusLabel() }}</span></td></tr>
                    @endforeach
                </table>
            @endif
        </div>
    </div>
@endif
@endsection
