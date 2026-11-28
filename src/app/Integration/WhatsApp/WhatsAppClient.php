<?php

namespace App\Integration\WhatsApp;

use App\Models\IntegrationSetting;
use Illuminate\Support\Facades\Http;

/**
 * 2.11 · WhatsApp Business Platform (Cloud API de Meta). Configuración en Integraciones → WhatsApp:
 * phone_number_id, business_number y graph_version; el token de acceso se guarda cifrado.
 */
class WhatsAppClient
{
    private ?IntegrationSetting $settings = null;

    /** Siempre la configuración actual: el controlador puede vivir más que una petición (y en las pruebas, varias). */
    public function settings(): IntegrationSetting
    {
        return $this->settings = IntegrationSetting::for('whatsapp');
    }

    public function refresh(): void
    {
        $this->settings = null;
    }

    public function enabled(): bool
    {
        $s = $this->settings();

        return $s->is_enabled && $s->option('phone_number_id') && (string) $s->secret !== '';
    }

    /** Número RD con código de país: 8095551234 → 18095551234. */
    public static function normalize(?string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', (string) $phone);
        if (strlen($d) === 10 && in_array(substr($d, 0, 3), ['809', '829', '849'], true)) {
            $d = '1'.$d;
        }

        return strlen($d) >= 10 && strlen($d) <= 15 ? $d : null;
    }

    /** @return array{ok: bool, id: ?string, error: ?string} */
    public function sendText(string $to, string $body): array
    {
        return $this->send(['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to,
            'type' => 'text', 'text' => ['preview_url' => false, 'body' => mb_substr($body, 0, 4096)]]);
    }

    /** Plantilla aprobada por Meta, con sus parámetros de cuerpo en orden. @return array{ok: bool, id: ?string, error: ?string} */
    public function sendTemplate(string $to, string $name, string $language, array $params = []): array
    {
        $template = ['name' => $name, 'language' => ['code' => $language ?: 'es']];
        if ($params) {
            $template['components'] = [['type' => 'body', 'parameters' => array_map(fn ($p) => ['type' => 'text', 'text' => $p === '' ? '-' : $p], $params)]];
        }

        return $this->send(['messaging_product' => 'whatsapp', 'to' => $to, 'type' => 'template', 'template' => $template]);
    }

    /**
     * 2.18.1 · Documento (PDF) con texto al pie: se sube a Meta y se envía por su id. Fuera de la ventana de 24 horas de la
     * conversación Meta solo acepta plantillas; el error se devuelve tal cual.
     *
     * @return array{ok: bool, id: ?string, error: ?string}
     */
    public function sendDocument(string $to, string $bytes, string $filename, string $caption = '', string $mime = 'application/pdf'): array
    {
        $s = $this->settings();
        try {
            $r = Http::withToken((string) $s->secret)->acceptJson()->timeout(40)->connectTimeout(8)
                ->attach('file', $bytes, $filename, ['Content-Type' => $mime])
                ->post($this->endpoint('media'), ['messaging_product' => 'whatsapp', 'type' => $mime]);
        } catch (\Throwable $e) {
            return ['ok' => false, 'id' => null, 'error' => 'Sin conexión con WhatsApp: '.mb_substr($e->getMessage(), 0, 200)];
        }
        $media = $r->json('id');
        if (! $r->successful() || ! $media) {
            return ['ok' => false, 'id' => null, 'error' => mb_substr((string) ($r->json('error.message') ?? 'WhatsApp no aceptó el archivo (HTTP '.$r->status().')'), 0, 500)];
        }

        return $this->send(['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'document',
            'document' => ['id' => (string) $media, 'filename' => $filename, 'caption' => mb_substr($caption, 0, 1024)]]);
    }

    private function endpoint(string $what): string
    {
        $s = $this->settings();

        return rtrim((string) $s->option('graph_base_url', 'https://graph.facebook.com'), '/').'/'
            .trim((string) $s->option('graph_version', 'v23.0'), '/').'/'.$s->option('phone_number_id').'/'.$what;
    }

    /** @return array{ok: bool, id: ?string, error: ?string} */
    private function send(array $payload): array
    {
        $s = $this->settings();
        $url = $this->endpoint('messages');
        try {
            $r = Http::withToken((string) $s->secret)->acceptJson()->timeout(20)->connectTimeout(8)->post($url, $payload);
        } catch (\Throwable $e) {
            return ['ok' => false, 'id' => null, 'error' => 'Sin conexión con WhatsApp: '.mb_substr($e->getMessage(), 0, 200)];
        }
        $id = $r->json('messages.0.id');
        if ($r->successful() && $id) {
            return ['ok' => true, 'id' => (string) $id, 'error' => null];
        }

        return ['ok' => false, 'id' => null, 'error' => mb_substr((string) ($r->json('error.message') ?? 'WhatsApp respondió HTTP '.$r->status()), 0, 500)];
    }
}
