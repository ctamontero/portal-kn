<?php

namespace App\Domain\Fleet;

use App\Integration\Sicf\SicfClient;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/**
 * 2.12 · Lectura con IA del comprobante de combustible. El portal no llama a la IA: pasa la foto al SICF
 * (firma HMAC, el cuerpo JSON entra en la firma) y devuelve su respuesta tal cual. No guarda la foto:
 * se guarda cuando se registra la carga.
 */
class FuelReceiptReader
{
    public const UNAVAILABLE = 'La lectura automática no está disponible; complete los datos a mano.';

    public function __construct(private readonly SicfClient $sicf)
    {
    }

    /** @return array{0: int, 1: array<string, mixed>} código HTTP y cuerpo para la app o la pantalla */
    public function read(UploadedFile $photo): array
    {
        if (! $this->sicf->enabled()) {
            return [503, ['success' => false, 'message' => self::UNAVAILABLE]];
        }
        try {
            $r = $this->sicf->post('api/portal/v1/fuel-receipts/read', ['archivo_base64' => base64_encode((string) file_get_contents($photo->getRealPath()))], 90);
        } catch (\Throwable $e) {
            Log::warning('Portal KN · lectura de comprobante: '.$e->getMessage());

            return [503, ['success' => false, 'message' => 'El SICF no respondió. '.self::UNAVAILABLE]];
        }
        if ($r->successful() && is_array($r->json('data'))) {
            return [200, $r->json()];
        }
        if (in_array($r->status(), [401, 403], true)) {
            Log::warning('Portal KN · lectura de comprobante: el SICF rechazó la firma (HTTP '.$r->status().').');

            return [503, ['success' => false, 'message' => self::UNAVAILABLE]];
        }
        $status = $r->status() >= 400 ? $r->status() : 502;

        return [$status, ['success' => false, 'message' => (string) ($r->json('message') ?: self::UNAVAILABLE)]];
    }
}
