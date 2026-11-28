<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class IntegrationSecretCommand extends Command
{
    protected $signature = 'portalkn:integration-secret';

    protected $description = 'Genera una clave aleatoria para la API firmada con el SICF';

    public function handle(): int
    {
        $this->line(bin2hex(random_bytes(32)));

        return self::SUCCESS;
    }
}
