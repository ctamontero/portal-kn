{{-- 2.47 · compatibilidad de estilo con el perfil del puesto (orientación) --}}
@if ($fit)
    <span class="badge {{ $fit['level'] === 'alta' ? 'ok' : ($fit['level'] === 'media' ? 'warn' : 'off') }}" title="Compara el estilo de la persona con el esperado del puesto. Es una orientación, no un criterio de decisión.">{{ $fit['label'] }} · {{ $fit['score'] }}%</span>
@endif
