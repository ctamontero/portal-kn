<?php

namespace Tests\Concerns;

use App\Models\IntegrationSetting;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** DomISP simulado: responde por «resource» y registra lo que se le envía. */
trait DomispFake
{
    protected array $domispData = ['repair' => [], 'installation' => null, 'staff' => [], 'close_ok' => true];

    protected function configureDomisp(bool $enabled = true): IntegrationSetting
    {
        $s = IntegrationSetting::for('domisp');
        $s->fill(['is_enabled' => $enabled, 'config' => ['base_url' => 'https://domisp.test/api.php', 'timeout' => 5, 'import_limit' => 100, 'close_remote' => true]]);
        $s->secret = 'clave-domisp-de-prueba';
        $s->save();

        return $s;
    }

    protected function fakeDomisp(): void
    {
        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
            if (($request->header('X-API-Key')[0] ?? null) !== 'clave-domisp-de-prueba') {
                return Http::response(['status' => 'error', 'message' => 'API key inválida'], 401);
            }
            return match ($q['resource'] ?? '') {
                'orders' => ($q['type'] ?? '') === 'repair'
                    ? Http::response(['status' => 'success', 'data' => ['orders' => $this->domispData['repair']]])
                    : ($this->domispData['installation'] === null
                        ? Http::response(['status' => 'error', 'message' => 'Tipo no soportado'], 422)
                        : Http::response(['status' => 'success', 'data' => ['orders' => $this->domispData['installation']]])),
                'staff' => Http::response(['status' => 'success', 'data' => ['staff' => $this->domispData['staff']]]),
                'close_order' => $this->domispData['close_ok']
                    ? Http::response(['status' => 'success', 'data' => null, 'message' => 'Orden cerrada'])
                    : Http::response(['status' => 'error', 'message' => 'Orden no encontrada'], 404),
                'services' => Http::response(['status' => 'success', 'data' => ['service_status' => 'activo', 'plan' => '50 Mbps']]),
                'debt' => Http::response(['status' => 'success', 'data' => ['balance' => 1500]]),
                default => Http::response(['status' => 'error', 'message' => 'recurso desconocido'], 404),
            };
        });
    }
}
