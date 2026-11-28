<?php

namespace App\Console\Commands;

use App\Integration\Sicf\SicfClient;
use Illuminate\Console\Command;

/** Prueba la conexión firmada portal → SICF (API de volantes). No muestra datos de nadie. */
class SicfTestCommand extends Command
{
    protected $signature = 'portalkn:sicf-test';

    protected $description = 'Prueba la conexión firmada con la API de volantes del SICF';

    public function handle(SicfClient $sicf): int
    {
        if (! $sicf->enabled()) {
            $this->error('Falta SICF_API_URL o SICF_API_SECRET en el .env del portal.');

            return self::FAILURE;
        }
        try {
            $r = $sicf->get('api/portal/v1/payslips?employee_id=0');
        } catch (\Throwable $e) {
            $this->error('No se pudo conectar con el SICF: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($r->successful() && $r->json('success') === true) {
            $this->info('Conexión con el SICF: correcta (firma aceptada).');

            return self::SUCCESS;
        }
        $this->error('El SICF respondió HTTP '.$r->status().': '.($r->json('message') ?? mb_substr($r->body(), 0, 200)));
        $this->line(match ($r->status()) {
            401 => 'Las claves no coinciden: SICFRD_PORTAL_SECRET (SICF) debe ser igual a SICF_API_SECRET (portal). Luego config:cache en ambos.',
            403 => 'El SICF solo acepta la llamada desde la misma máquina: use SICF_API_URL=http://127.0.0.1',
            404 => 'El SICF aún no tiene la rama feature/api-portal-volantes integrada, o la URL no llega al SICF.',
            503 => 'Falta SICFRD_PORTAL_SECRET en el .env del SICF (y php artisan config:cache).',
            default => 'Revise SICF_API_URL.',
        });

        return self::FAILURE;
    }
}
