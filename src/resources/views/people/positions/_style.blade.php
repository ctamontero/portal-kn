{{-- 2.47 · barras del estilo esperado del puesto, opcionalmente comparadas con las de una persona --}}
@php($L = \App\Domain\Recruitment\Profile::DEFAULT_LABELS)
@foreach (\App\Domain\Recruitment\Profile::STYLES as $k)
    <div class="small" style="display:grid;grid-template-columns:190px 1fr 74px;gap:8px;align-items:center;margin:3px 0">
        <span>{{ $L[$k] }}</span>
        <div style="position:relative;height:10px;background:var(--soft);border-radius:6px;overflow:hidden">
            <span style="position:absolute;left:0;top:0;height:100%;width:{{ $ideal[$k] ?? 0 }}%;background:#c9d6ea"></span>
            @isset($scores)<span style="position:absolute;left:0;top:3px;height:4px;width:{{ $scores[$k] ?? 0 }}%;background:var(--blue)"></span>@endisset
        </div>
        <span>{{ $ideal[$k] ?? 0 }}%@isset($scores) · {{ $scores[$k] ?? 0 }}%@endisset</span>
    </div>
@endforeach
@isset($scores)<p class="muted small" style="margin:2px 0">Barra clara: esperado del puesto · línea azul: la persona.</p>@endisset
