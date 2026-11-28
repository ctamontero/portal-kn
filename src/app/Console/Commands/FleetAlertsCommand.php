<?php

namespace App\Console\Commands;

use App\Domain\Fleet\MaintenanceAlerts;
use Illuminate\Console\Command;

/** 2.20 · Avisa a gerentes y superusuarios del mantenimiento programado próximo o vencido (app, WhatsApp y correo). */
class FleetAlertsCommand extends Command
{
    protected $signature = 'portalkn:fleet-alerts';

    protected $description = 'Envía las alertas de mantenimiento programado de la flotilla';

    public function handle(MaintenanceAlerts $alerts): int
    {
        $r = $alerts->run();
        $this->info("Planes avisados: {$r['plans']} · destinatarios: {$r['recipients']} · push: {$r['push']} · WhatsApp: {$r['whatsapp']} · correos: {$r['email']}");

        return self::SUCCESS;
    }
}
