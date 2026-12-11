<?php

namespace App\Integration\Push;

use App\Models\DeviceToken;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Notificaciones a la app Android por Firebase Cloud Messaging (API HTTP v1).
 * Se activa al poner la cuenta de servicio de Firebase en el servidor
 * (FIREBASE_CREDENTIALS = ruta del JSON). Sin eso no hace nada.
 * Un fallo al notificar nunca impide asignar una orden.
 */
class PushNotifier
{
    public function enabled(): bool
    {
        $path = (string) config('portalkn.push.credentials');

        return $path !== '' && is_readable($path);
    }

    public function orderAssigned(WorkOrder $order): int
    {
        $sent = 0;
        foreach ($this->workers($order) as $userId) {
            $sent += $this->toUser($userId, 'Nueva orden asignada', trim($order->code.' · '.($order->client_name ?? $order->title)),
                ['type' => 'order_assigned', 'order_id' => (string) $order->id, 'code' => $order->code]);
        }

        return $sent;
    }

    /** 2.33 · Usuarios del técnico principal y de sus compañeros de brigada en la orden. */
    private function workers(WorkOrder $order): array
    {
        return collect([$order->technician?->user?->id])->concat($order->members->map(fn ($e) => $e->user?->id))
            ->filter()->unique()->values()->all();
    }

    /** 2.32 · Recordatorio de una orden vencida o asignada sin salir (se repite cada N minutos y reemplaza el aviso anterior). */
    public function orderAlert(WorkOrder $order, string $kind): int
    {
        [$title, $body] = $kind === 'overdue'
            ? ['🚩 Orden vencida', $order->code.' · '.($order->client_name ?? $order->title).' · venció '.$order->due_at?->format('d/m h:i A')]
            : ['⏰ Orden sin salir', $order->code.' · '.($order->client_name ?? $order->title).' · márquela «En camino» cuando salga'];

        $sent = 0;
        foreach ($this->workers($order) as $userId) {
            $sent += $this->toUser($userId, $title, $body, ['type' => 'order_alert', 'kind' => $kind, 'order_id' => (string) $order->id, 'code' => $order->code],
                'ordenes', 'order-'.$order->id);
        }

        return $sent;
    }

    /** Envía a todos los teléfonos activos del usuario. Devuelve cuántos aceptó Firebase. */
    public function toUser(int $userId, string $title, string $body, array $data = [], string $channel = 'ordenes', ?string $tag = null): int
    {
        if (! $this->enabled()) {
            return 0;
        }
        $sent = 0;
        foreach (DeviceToken::where('user_id', $userId)->whereNull('revoked_at')->whereNotNull('fcm_token')->get() as $device) {
            try {
                $sent += $this->send($device, $title, $body, $data, $channel, $tag) ? 1 : 0;
            } catch (\Throwable $e) {
                Log::warning('Portal KN push: '.$e->getMessage());
            }
        }

        return $sent;
    }

    private function send(DeviceToken $device, string $title, string $body, array $data, string $channel, ?string $tag = null): bool
    {
        $creds = $this->credentials();
        $response = Http::withToken($this->accessToken($creds))->timeout(10)
            ->post("https://fcm.googleapis.com/v1/projects/{$creds['project_id']}/messages:send", ['message' => [
                'token' => $device->fcm_token,
                'notification' => ['title' => $title, 'body' => mb_substr($body, 0, 180)],
                'data' => array_map('strval', $data),
                // 2.32 · con «tag» el aviso repetido reemplaza al anterior en vez de acumularse
                'android' => ['priority' => 'high', 'notification' => ['channel_id' => $channel, 'sound' => 'default'] + ($tag ? ['tag' => $tag] : [])],
            ]]);
        if ($response->status() === 404 || str_contains((string) $response->body(), 'UNREGISTERED')) {
            $device->forceFill(['fcm_token' => null])->saveQuietly(); // la app se reinstaló o cambió de token
        }

        return $response->successful();
    }

    private function credentials(): array
    {
        $json = json_decode((string) file_get_contents((string) config('portalkn.push.credentials')), true);
        if (! is_array($json) || empty($json['client_email']) || empty($json['private_key']) || empty($json['project_id'])) {
            throw new \RuntimeException('El archivo de credenciales de Firebase no es válido.');
        }

        return $json;
    }

    /** OAuth2 con la cuenta de servicio (JWT firmado RS256); el token dura 1 hora y se guarda 50 min. */
    private function accessToken(array $creds): string
    {
        return Cache::remember('portalkn:fcm-token:'.md5($creds['client_email']), 3000, function () use ($creds) {
            $now = time();
            $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
            $unsigned = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$b64(json_encode([
                'iss' => $creds['client_email'], 'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token', 'iat' => $now, 'exp' => $now + 3600,
            ]));
            if (! openssl_sign($unsigned, $signature, $creds['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new \RuntimeException('No se pudo firmar la solicitud a Firebase.');
            }
            $response = Http::asForm()->timeout(10)->post('https://oauth2.googleapis.com/token', [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $unsigned.'.'.$b64($signature),
            ]);
            if (! $response->successful() || ! $response->json('access_token')) {
                throw new \RuntimeException('Firebase rechazó las credenciales: HTTP '.$response->status());
            }

            return (string) $response->json('access_token');
        });
    }
}
