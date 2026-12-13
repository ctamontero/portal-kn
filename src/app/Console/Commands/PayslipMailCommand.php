<?php

namespace App\Console\Commands;

use App\Domain\SelfService\PayslipMailer;
use Illuminate\Console\Command;

/** 2.39 · Termina de enviar por correo los comprobantes de pago que quedaron en cola. */
class PayslipMailCommand extends Command
{
    protected $signature = 'portalkn:payslip-mail';

    protected $description = 'Envía los comprobantes de pago en cola por correo';

    public function handle(PayslipMailer $mailer): int
    {
        $this->info('Comprobantes enviados: '.$mailer->processPending());

        return self::SUCCESS;
    }
}
