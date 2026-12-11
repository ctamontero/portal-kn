{{-- 2.36 · Cerrar la orden: después de la encuesta, solo secretaría, encargado o superusuario --}}
@if ($office && $order->awaitsClose() && ! $surveyPending)
    <div class="card" id="cerrar" style="border:2px solid var(--blue)">
        <h2 style="margin-top:0">🔒 Cerrar la orden</h2>
        <p class="muted" style="margin-top:0">El técnico la completó el {{ $order->completed_at?->format('d/m/Y h:i A') }}.
            Encuesta: {{ $order->survey ? \App\Models\OrderSurvey::fmt($order->survey->score).' de 5' : (\App\Models\OrderSurvey::STATUSES[$order->survey_status] ?? 'no aplica') }}.
            @if ($order->remote_close_state === 'survey') Al cerrarla se cierra también el ticket en DomISP.@endif</p>
        @error('close')<div class="alert bad">{{ $message }}</div>@enderror
        @if (auth()->user()->hasPermission('orders.close'))
            <form method="post" action="{{ route('orders.close', $order) }}">@csrf<button class="btn" type="submit">🔒 Cerrar orden</button></form>
        @else
            <p class="small" style="margin:0">La cierra la secretaría, el encargado o un superusuario.</p>
        @endif
    </div>
@endif
