<?php

namespace App\Console\Commands;

use App\Domain\Recruitment\Relay;
use Illuminate\Console\Command;

/** 2.45 · Envía las evaluaciones nuevas a la página pública y recoge las respuestas (conexión saliente, sin abrir puertos). */
class RecruitmentRelayCommand extends Command
{
    protected $signature = 'portalkn:recruitment-relay';

    protected $description = 'Sincroniza las evaluaciones con la página pública de candidatos';

    public function handle(Relay $relay): int
    {
        if (! Relay::enabled()) {
            $this->line('Evaluación pública desactivada.');

            return self::SUCCESS;
        }
        try {
            $r = $relay->sync();
            $this->info("Enviadas {$r['pushed']} · recogidas {$r['collected']} · borradas del relevo {$r['forgotten']}");
        } catch (\Throwable $e) {
            Relay::recordError($e->getMessage());
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
