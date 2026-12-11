<?php

namespace App\Console\Commands;

use App\Domain\Orders\OrderClock;
use App\Integration\Push\PushNotifier;
use Illuminate\Console\Command;

/**
 * 2.32 · Recordatorio al técnico (aviso en el teléfono) de sus órdenes vencidas y de las asignadas sin salir,
 * cada N minutos (configurable) y solo dentro de su horario laboral. La secretaría las ve en el portal.
 */
class OrderAlertsCommand extends Command
{
    protected $signature = 'portalkn:order-alerts';

    protected $description = 'Avisa a los técnicos de sus órdenes vencidas o asignadas sin salir';

    public function handle(PushNotifier $push): int
    {
        // 2.34 · encuestas que pasaron el plazo: se cierran en DomISP sin encuesta
        $expired = app(\App\Domain\Orders\OrderSurveys::class)->expire();
        $clock = new OrderClock;
        $every = max(1, $clock->settings()->reminder_minutes);
        $alerts = $clock->alerts();
        $sent = 0;
        foreach (['overdue' => $alerts['overdue'], 'unstarted' => $alerts['unstarted']] as $kind => $orders) {
            foreach ($orders as $order) {
                if (! $order->technician || ! $clock->isWorkingTime($order->technician)) {
                    continue;
                }
                if ($order->alert_sent_at && $order->alert_sent_at->gt(now()->subMinutes($every)->addSeconds(20))) {
                    continue;
                }
                $push->orderAlert($order, $kind);
                $order->forceFill(['alert_sent_at' => now()])->saveQuietly();
                $sent++;
            }
        }
        $this->info("Avisos enviados: {$sent}. Encuestas vencidas: {$expired}.");

        return self::SUCCESS;
    }
}
