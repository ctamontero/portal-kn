<?php

namespace App\Integration\Sicf;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Cliente saliente hacia el SICF-RD. En la Fase 1 solo existe la prueba de
 * conexión (ping); los intercambios de datos se agregan en fases posteriores
 * cuando el SICF publique su API (fase propia del SICF, con su aprobación).
 */
class SicfClient
{
    public function enabled(): bool
    {
        return (bool) config('portalkn.sicf.base_url') && (bool) config('portalkn.sicf.outbound_secret');
    }

    public function get(string $path): Response
    {
        return $this->send('GET', $path, '');
    }

    /** El cuerpo JSON entra en la firma (hex SHA-256 del cuerpo exacto que se envía). */
    public function post(string $path, array $payload, int $timeout = 10): Response
    {
        return $this->send('POST', $path, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $timeout);
    }

    private function send(string $method, string $path, string $body, int $timeout = 10): Response
    {
        if (! $this->enabled()) {
            throw new RuntimeException('La conexión con el SICF no está configurada (SICF_API_URL / SICF_API_SECRET).');
        }
        $base = rtrim((string) config('portalkn.sicf.base_url'), '/');
        $urlPath = (string) parse_url($base, PHP_URL_PATH).'/'.ltrim($path, '/');
        $headers = RequestSigner::headers('portal-kn', (string) config('portalkn.sicf.outbound_secret'), $method, $urlPath, $body);

        return Http::withHeaders($headers + ['Accept' => 'application/json', 'Content-Type' => 'application/json'])
            ->timeout($timeout)->connectTimeout(8)
            ->withBody($body, 'application/json')
            ->send($method, $base.'/'.ltrim($path, '/'));
    }
}
