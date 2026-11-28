<span @class(['badge',
    'ok' => $order->status === 'completed',
    'bad' => $order->isOverdue(),
    'off' => in_array($order->status, ['cancelled', 'postponed']),
    'warn' => in_array($order->status, ['en_route', 'in_progress']) && ! $order->isOverdue(),
])>{{ $order->statusLabel() }}{{ $order->isOverdue() ? ' · vencida' : '' }}</span>
