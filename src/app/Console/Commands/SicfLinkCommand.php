<?php

namespace App\Console\Commands;

use App\Domain\People\SicfEmployeeLinker;
use Illuminate\Console\Command;

/** 2.11 · Enlaza las fichas del portal con las del SICF por la cédula (para los volantes de pago). */
class SicfLinkCommand extends Command
{
    protected $signature = 'portalkn:sicf-link';

    protected $description = 'Enlaza las fichas de empleados con el SICF por la cédula';

    public function handle(SicfEmployeeLinker $linker): int
    {
        $r = $linker->linkAll();
        $r['status'] === 'ok' ? $this->info($r['message']) : $this->warn($r['message']);

        return self::SUCCESS;
    }
}
