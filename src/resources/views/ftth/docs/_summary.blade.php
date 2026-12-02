<div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;margin-bottom:12px">
    <div class="card" style="margin:0"><div class="muted small">Fibra (cable)</div><b style="font-size:20px">{{ number_format($summary['cable_m']) }} m</b>
        <div class="small muted">{{ number_format($summary['route_m']) }} m de ruta + {{ number_format($summary['slack_m']) }} m reserva</div></div>
    <div class="card" style="margin:0"><div class="muted small">Kilómetros de fibra</div><b style="font-size:20px">{{ number_format($summary['fiber_km'], 2) }} km</b><div class="small muted">metros × hilos</div></div>
    <div class="card" style="margin:0"><div class="muted small">Hilos</div><b style="font-size:20px">{{ $summary['strands']['used'] }} / {{ $summary['strands']['total'] }}</b>
        <div class="small muted">en uso · {{ $summary['strands']['free'] }} libres @if ($summary['strands']['damaged']) · {{ $summary['strands']['damaged'] }} dañados @endif</div></div>
    <div class="card" style="margin:0"><div class="muted small">Puertos NAP / ODF</div><b style="font-size:20px">{{ $summary['ports']['used'] }} / {{ $summary['ports']['total'] }}</b><div class="small muted">{{ $summary['ports']['free'] }} libres</div></div>
    <div class="card" style="margin:0"><div class="muted small">Empalmes</div><b style="font-size:20px">{{ $summary['splices'] }}</b>
        <div class="small muted">@if ($summary['avg_loss'] !== null)pérdida media {{ number_format($summary['avg_loss'], 2) }} dB @else sin medir @endif</div></div>
    <div class="card" style="margin:0"><div class="muted small">Postes · fotos</div><b style="font-size:20px">{{ $summary['poles'] }} · {{ $summary['photos'] }}</b></div>
</div>
@if ($summary['by_type'])
    <p class="small">@foreach ($summary['by_type'] as $t => $n)<span class="badge off" style="margin:0 4px 4px 0;display:inline-block">{{ \App\Models\FtthElement::TYPES[$t] ?? $t }}: {{ $n }}</span>@endforeach</p>
@endif
