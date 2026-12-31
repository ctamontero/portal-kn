<?php

namespace App\Console\Commands;

use App\Domain\Attendance\AutoCheckout;
use Illuminate\Console\Command;

/** 2.51 · Salida automática de los técnicos que no marcaron su salida (corre cada minuto; actúa después de la hora de corte). */
class AutoCheckoutCommand extends Command
{
    protected $signature = 'portalkn:auto-checkout';

    protected $description = 'Registra la salida de los técnicos sin salida después de la hora de corte y cierra su sesión';

    public function handle(AutoCheckout $auto): int
    {
        $n = $auto->run();
        if ($n) {
            $this->info("Salidas automáticas registradas: $n");
        }

        return self::SUCCESS;
    }
}
