<?php

namespace App\Domain\Messaging;

use App\Domain\Identity\AccessControlException;
use App\Integration\WhatsApp\WhatsAppClient;
use App\Models\MessageLog;
use App\Models\MessageTemplate;
use App\Models\SiteRequest;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\Log;

/**
 * 2.11 · Mensajes de WhatsApp a clientes. Dos formas:
 *  - «link»: abre WhatsApp en el equipo con el texto listo (no necesita nada configurado);
 *  - «api»: lo envía el portal con la Cloud API de Meta (si está configurada).
 * Todo queda en la bitácora.
 */
class MessageService
{
    public const DEFAULTS = [
        'en_camino' => ['Técnico en camino', 'Hola {cliente}, le saluda {empresa}. Su técnico {tecnico} va en camino para atender su orden {orden}. Cualquier duda, escríbanos por aquí.', true],
        'completada' => ['Orden completada', 'Hola {cliente}, su orden {orden} fue completada. Gracias por preferir a {empresa}. Si algo no quedó bien, respóndanos este mensaje.', false],
        'pospuesta' => ['Visita pospuesta', 'Hola {cliente}, le saluda {empresa}. La visita de su orden {orden} se reprogramó; le confirmaremos la nueva fecha. Disculpe el inconveniente.', false],
        'solicitud' => ['Respuesta a solicitud del sitio', 'Hola {cliente}, le saluda {empresa}. Recibimos su solicitud desde nuestra página y queremos ayudarle. ¿Cuándo podemos llamarle?', false],
        'general' => ['Mensaje general', 'Hola {cliente}, le saluda {empresa}. ', false],
    ];

    public function __construct(private readonly WhatsAppClient $whatsapp)
    {
    }

    public static function ensureDefaults(): void
    {
        foreach (self::DEFAULTS as $key => [$name, $body, $auto]) {
            MessageTemplate::firstOrCreate(['key' => $key], ['name' => $name, 'body' => $body, 'auto' => $auto, 'active' => true]);
        }
    }

    public function apiEnabled(): bool
    {
        return $this->whatsapp->enabled();
    }

    /** @return array<string, string> */
    public static function companyVars(): array
    {
        $c = SiteSetting::current()->content;

        return ['empresa' => $c['company'] ?? 'Kamsys Network', 'telefono' => $c['phone'] ?? '', 'fecha' => now()->format('d/m/Y')];
    }

    /** @return array<string, string> */
    public static function orderVars(WorkOrder $order): array
    {
        $tech = $order->technician;

        return self::companyVars() + [
            'cliente' => self::firstName($order->client_name), 'orden' => (string) $order->code, 'nic' => (string) $order->nic,
            'tecnico' => $tech ? trim((string) $tech->first_name) : 'asignado',
        ];
    }

    public static function link(string $phone, string $text): string
    {
        return 'https://wa.me/'.$phone.'?text='.rawurlencode($text);
    }

    /**
     * Prepara (link) o envía (api) un mensaje de una orden.
     *
     * @return array{mode: string, url: ?string, ok: bool, message: string}
     */
    public function forOrder(User $by, WorkOrder $order, string $templateKey, ?string $body, string $mode): array
    {
        $to = WhatsAppClient::normalize($order->client_phone);
        if (! $to) {
            throw new AccessControlException('La orden no tiene un teléfono válido del cliente.');
        }

        return $this->deliver($by, $to, $templateKey, $body, self::orderVars($order), $mode, ['work_order_id' => $order->id]);
    }

    /** @return array{mode: string, url: ?string, ok: bool, message: string} */
    public function forRequest(User $by, SiteRequest $req, string $templateKey, ?string $body, string $mode): array
    {
        $to = WhatsAppClient::normalize($req->phone);
        if (! $to) {
            throw new AccessControlException('La solicitud no tiene un teléfono válido.');
        }

        return $this->deliver($by, $to, $templateKey, $body, self::companyVars() + ['cliente' => self::firstName($req->name)], $mode, ['site_request_id' => $req->id]);
    }

    /** Aviso automático al marcar «En camino» (solo con la API configurada y la plantilla aprobada en Meta). */
    public function onEnRoute(WorkOrder $order): void
    {
        try {
            $tpl = MessageTemplate::where('key', 'en_camino')->where('active', true)->where('auto', true)->first();
            $to = WhatsAppClient::normalize($order->client_phone);
            if (! $tpl || ! $tpl->meta_template || ! $to || ! $this->whatsapp->enabled()) {
                return;
            }
            $vars = self::orderVars($order->loadMissing('technician'));
            $r = $this->whatsapp->sendTemplate($to, $tpl->meta_template, $tpl->meta_language, $tpl->parameters($vars));
            MessageLog::create(['mode' => 'api', 'recipient' => $to, 'template_key' => 'en_camino', 'body' => $tpl->render($vars),
                'status' => $r['ok'] ? 'sent' : 'failed', 'provider_id' => $r['id'], 'error' => $r['error'], 'work_order_id' => $order->id]);
        } catch (\Throwable $e) {
            Log::warning('Portal KN WhatsApp en camino: '.$e->getMessage());
        }
    }

    /** @return array{mode: string, url: ?string, ok: bool, message: string} */
    private function deliver(User $by, string $to, string $templateKey, ?string $body, array $vars, string $mode, array $link): array
    {
        $tpl = MessageTemplate::where('key', $templateKey)->first();
        $text = trim((string) ($body ?? $tpl?->render($vars) ?? ''));
        if ($text === '') {
            throw new AccessControlException('Escriba el mensaje.');
        }
        if ($mode === 'api') {
            if (! $this->whatsapp->enabled()) {
                throw new AccessControlException('WhatsApp (API) no está configurado: use «Abrir WhatsApp».');
            }
            // Texto libre solo dentro de las 24 h desde que el cliente escribió; si no, la plantilla aprobada
            $useTemplate = $tpl && $tpl->meta_template && $body === null;
            $r = $useTemplate ? $this->whatsapp->sendTemplate($to, $tpl->meta_template, $tpl->meta_language, $tpl->parameters($vars))
                : $this->whatsapp->sendText($to, $text);
            MessageLog::create(['mode' => 'api', 'recipient' => $to, 'template_key' => $tpl?->key, 'body' => $text,
                'status' => $r['ok'] ? 'sent' : 'failed', 'provider_id' => $r['id'], 'error' => $r['error'], 'user_id' => $by->id] + $link);

            return ['mode' => 'api', 'url' => null, 'ok' => $r['ok'], 'message' => $r['ok'] ? 'Mensaje enviado por WhatsApp.' : 'WhatsApp no lo aceptó: '.$r['error']];
        }
        MessageLog::create(['mode' => 'link', 'recipient' => $to, 'template_key' => $tpl?->key, 'body' => $text, 'status' => 'opened', 'user_id' => $by->id] + $link);

        return ['mode' => 'link', 'url' => self::link($to, $text), 'ok' => true, 'message' => 'Abriendo WhatsApp…'];
    }

    private static function firstName(?string $name): string
    {
        $name = trim((string) $name);

        return $name === '' ? 'cliente' : mb_convert_case(mb_strtolower(explode(' ', $name)[0]), MB_CASE_TITLE);
    }
}
