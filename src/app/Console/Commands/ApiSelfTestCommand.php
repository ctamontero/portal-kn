<?php

namespace App\Console\Commands;

use App\Integration\Sicf\RequestSigner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

/**
 * Prueba de punta a punta de la API firmada a través de Nginx, haciéndose
 * pasar por el SICF con su clave. Confirma que la firma, la subcarpeta /portal
 * y el registro de nonces funcionan en el servidor real.
 */
class ApiSelfTestCommand extends Command
{
    protected $signature = 'portalkn:api-selftest {--url= : URL base (por defecto APP_URL)}';

    protected $description = 'Llama a /api/v1/ping firmado como el SICF-RD y muestra el resultado';

    public function handle(): int
    {
        $secret = (string) (config('portalkn.integration_clients')['sicf-rd'] ?? '');
        if (strlen($secret) < 32) {
            $this->error('PORTALKN_INBOUND_SECRET_SICF no está configurada.');

            return self::FAILURE;
        }
        $base = rtrim((string) ($this->option('url') ?: config('app.url')), '/');
        $path = rtrim((string) parse_url($base, PHP_URL_PATH), '/').'/api/v1/ping';
        $host = (string) parse_url($base, PHP_URL_HOST);
        $headers = RequestSigner::headers('sicf-rd', $secret, 'GET', $path, '');

        try {
            // Se llama por 127.0.0.1 con el Host público para no depender de la red.
            $response = Http::withHeaders($headers + ['Accept' => 'application/json', 'Host' => $host])
                ->timeout(10)->get('http://127.0.0.1'.$path);
        } catch (\Throwable $e) {
            $this->error('Sin conexión: '.$e->getMessage());

            return self::FAILURE;
        }
        if ($response->successful() && $response->json('success') === true) {
            $this->info("API firmada OK · {$response->json('system')} {$response->json('version')}");

            return self::SUCCESS;
        }
        $this->error("La API respondió {$response->status()}: ".($response->json('message') ?? substr($response->body(), 0, 200)));

        return self::FAILURE;
    }
}
