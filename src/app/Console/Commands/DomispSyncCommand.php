<?php

namespace App\Console\Commands;

use App\Domain\Orders\DomispSync;
use Illuminate\Console\Command;

/** Trae los tickets de DomISP y reintenta los cierres pendientes. La programa el cron cada 5 minutos. */
class DomispSyncCommand extends Command
{
    protected $signature = 'portalkn:domisp-sync';

    protected $description = 'Sincroniza las órdenes de trabajo con DomISP';

    public function handle(DomispSync $sync): int
    {
        $run = $sync->run('schedule');
        $this->line("Recibidos {$run->received} · nuevos {$run->imported} · actualizados {$run->updated} · cerrados en DomISP {$run->closed_remotely} · errores {$run->errors}");
        $this->line($run->message);

        return $run->errors > 0 ? self::FAILURE : self::SUCCESS;
    }
}
