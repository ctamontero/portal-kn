<span @class(['badge',
    'ok' => $order->status === 'completed',
    'bad' => $order->isOverdue(),
    'off' => in_array($order->status, ['cancelled', 'postponed']),
    'warn' => in_array($order->status, ['en_route', 'in_progress']) && ! $order->isOverdue(),
])>{{ $order->statusLabel() }}{{ $order->isOverdue() ? ' · vencida' : '' }}</span>
@if ($order->isOverdue())<span class="flag-overdue" title="Vencida">🚩</span>@endif
@if (in_array($order->id, $unstartedIds ?? [], true) || (($unstarted ?? false) === true && $order->status === 'assigned'))<span class="badge warn" title="Asignada y sin marcar «En camino»">⏰ Sin salir</span>@endif
@if ($order->awaitsNoSignatureApproval())<span class="badge warn" title="Cliente no presente: la oficina debe aprobarla">Sin firma · por aprobar</span>@endif
@if ($order->status === 'completed' && $order->survey_status === 'pending')<span class="badge warn" title="Falta la encuesta de satisfacción">📋 Por encuestar</span>@endif
