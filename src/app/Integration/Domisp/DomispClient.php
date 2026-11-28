<?php

namespace App\Integration\Domisp;

use App\Models\IntegrationSetting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Cliente de la API de DomISP (mismo protocolo que usaba el portal anterior):
 *   GET/POST {base_url}?resource=<recurso>&…   cabecera X-API-Key
 *   respuesta {"status":"success","data":…,"message":…}
 * Recursos usados: orders, services, debt, clients, staff, close_order.
 */
class DomispClient
{
    public const KEY = 'domisp';

    private ?IntegrationSetting $settings = null;

    public function settings(): IntegrationSetting
    {
        return $this->settings ??= IntegrationSetting::for(self::KEY);
    }

    public function refresh(): void
    {
        $this->settings = null;
    }

    public function isReady(): bool
    {
        $s = $this->settings();

        return $s->is_enabled && $s->option('base_url') && (string) $s->secret !== '';
    }

    public function get(string $resource, array $query = [], ?int $timeout = null): mixed
    {
        return $this->send('GET', $resource, $query, null, $timeout);
    }

    public function post(string $resource, array $body, ?int $timeout = null): mixed
    {
        return $this->send('POST', $resource, [], $body, $timeout);
    }

    /** @return list<array> órdenes del tipo dado (repair, installation…) */
    public function orders(string $type, int $limit): array
    {
        $data = $this->get('orders', ['type' => $type, 'limit' => $limit]);
        $orders = is_array($data) ? ($data['orders'] ?? (array_is_list($data) ? $data : [])) : [];

        return array_values(array_filter($orders, 'is_array'));
    }

    /** @return list<array{id:int,name:string,role:?string}> */
    public function staff(): array
    {
        $data = $this->get('staff');
        $staff = is_array($data) ? ($data['staff'] ?? (array_is_list($data) ? $data : [])) : [];
        $out = [];
        foreach (array_filter($staff, 'is_array') as $row) {
            $id = (int) self::pick($row, ['id', 'staff_id']);
            if ($id > 0) {
                $out[] = ['id' => $id, 'name' => (string) self::pick($row, ['name', 'full_name', 'nombre'], "Personal {$id}"),
                    'role' => self::pick($row, ['role', 'position', 'cargo'])];
            }
        }

        return $out;
    }

    public function closeOrder(int $orderId, int $staffId, string $observations): void
    {
        $this->post('close_order', ['order_id' => $orderId, 'staff_id' => $staffId, 'observations' => mb_substr($observations, 0, 1000)]);
    }

    private function send(string $method, string $resource, array $query, ?array $body, ?int $timeout): mixed
    {
        $s = $this->settings();
        if (! $this->isReady()) {
            throw new DomispException('La conexión con DomISP no está configurada o está desactivada.');
        }
        $base = (string) $s->option('base_url');
        if (! str_starts_with(strtolower($base), 'https://')) {
            throw new DomispException('La URL de DomISP debe usar HTTPS.');
        }
        $url = $base.(str_contains($base, '?') ? '&' : '?').http_build_query(['resource' => $resource] + $query, '', '&', PHP_QUERY_RFC3986);
        $timeout ??= max(5, min(60, (int) $s->option('timeout', 20)));

        try {
            $request = Http::withHeaders(['X-API-Key' => (string) $s->secret, 'Accept' => 'application/json'])
                ->withUserAgent('Portal-KN/'.config('portalkn.version'))
                ->connectTimeout(min(8, $timeout))->timeout($timeout);
            $response = $method === 'POST' ? $request->asJson()->post($url, $body ?? []) : $request->get($url);
        } catch (ConnectionException $e) {
            throw new DomispException('No fue posible conectar con DomISP: '.mb_substr($e->getMessage(), 0, 200));
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new DomispException("DomISP respondió HTTP {$response->status()} sin JSON válido.");
        }
        if (! $response->successful() || strtolower((string) ($json['status'] ?? '')) !== 'success') {
            throw new DomispException("DomISP HTTP {$response->status()}: ".mb_substr((string) ($json['message'] ?? 'sin descripción'), 0, 300));
        }

        return $json['data'] ?? null;
    }

    /** Primer valor no vacío entre varias claves (la API no siempre usa los mismos nombres). */
    public static function pick(array $source, array $keys, mixed $default = null): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $source) && $source[$key] !== null && ! (is_string($source[$key]) && trim($source[$key]) === '')) {
                return $source[$key];
            }
        }

        return $default;
    }
}
