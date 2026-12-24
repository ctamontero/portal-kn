<?php

namespace App\Console\Commands;

use App\Domain\SelfService\PayslipMailer;
use App\Integration\Mail\MailSettings;
use Illuminate\Console\Command;

/** 2.44 · En cuanto la nómina aprueba un pago de vacaciones, envía su volante por correo al empleado (una sola vez). */
class PayslipVacationMailCommand extends Command
{
    protected $signature = 'portalkn:payslip-vacaciones {--dias=3 : Días hacia atrás que se revisan}';

    protected $description = 'Envía por correo los volantes de vacaciones recién aprobados en el SICF';

    public function handle(PayslipMailer $mailer): int
    {
        if (! MailSettings::enabled()) {
            $this->info('El correo no está configurado: no se envía nada.');

            return self::SUCCESS;
        }
        $r = $mailer->queueApprovedVacations(max(1, (int) $this->option('dias')));
        $this->info("Volantes de vacaciones en cola: {$r['queued']} · sin correo: {$r['skipped']}");

        return self::SUCCESS;
    }
}
