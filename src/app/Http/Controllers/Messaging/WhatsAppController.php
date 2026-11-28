<?php

namespace App\Http\Controllers\Messaging;

use App\Domain\Audit\AuditLogger;
use App\Domain\Identity\AccessControlException;
use App\Domain\Messaging\MessageService;
use App\Http\Controllers\Controller;
use App\Integration\WhatsApp\WhatsAppClient;
use App\Models\MessageLog;
use App\Models\MessageTemplate;
use App\Models\SiteRequest;
use App\Models\WorkOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** 2.11 · WhatsApp: configuración de la Cloud API, plantillas, bitácora y mensajes a clientes. */
class WhatsAppController extends Controller
{
    public function __construct(private readonly MessageService $messages, private readonly WhatsAppClient $whatsapp)
    {
    }

    public function settings(): View
    {
        MessageService::ensureDefaults();

        return view('messaging.settings', [
            'settings' => $this->whatsapp->settings(),
            'templates' => MessageTemplate::orderBy('id')->get(),
            'logs' => MessageLog::with(['user', 'order'])->latest('id')->limit(40)->get(),
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'phone_number_id' => ['nullable', 'string', 'max:40', 'regex:/^\d+$/'],
            'business_number' => ['nullable', 'string', 'max:30'],
            'graph_version' => ['required', 'string', 'max:10', 'regex:/^v\d+\.\d+$/'],
            'access_token' => ['nullable', 'string', 'min:20', 'max:1000'],
        ]);
        $s = $this->whatsapp->settings();
        if (($data['enabled'] ?? false) && (! ($data['phone_number_id'] ?? null) || (! ($data['access_token'] ?? null) && ! $s->secret))) {
            return back()->withErrors(['phone_number_id' => 'Para activarla hacen falta el Phone Number ID y el token de acceso.']);
        }
        $before = ['enabled' => $s->is_enabled] + ($s->config ?? []);
        $s->is_enabled = (bool) ($data['enabled'] ?? false);
        $s->config = ['phone_number_id' => $data['phone_number_id'] ?? null, 'business_number' => $data['business_number'] ?? null,
            'graph_version' => $data['graph_version']];
        if ($data['access_token'] ?? null) {
            $s->secret = $data['access_token'];
        }
        $s->updated_by = $request->user()->id;
        $s->save();
        $this->whatsapp->refresh();
        $audit->record('integrations.whatsapp_updated', $request->user(), $s, $before, ['enabled' => $s->is_enabled] + $s->config
            + ['token_changed' => (bool) ($data['access_token'] ?? null)]);

        return back()->with('status', 'Configuración de WhatsApp guardada.');
    }

    public function templates(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'templates' => ['required', 'array'],
            'templates.*.body' => ['required', 'string', 'max:1000'],
            'templates.*.meta_template' => ['nullable', 'string', 'max:120', 'regex:/^[a-z0-9_]+$/'],
            'templates.*.meta_language' => ['nullable', 'string', 'max:10'],
            'templates.*.auto' => ['boolean'],
            'templates.*.active' => ['boolean'],
        ], ['templates.*.meta_template.regex' => 'El nombre de la plantilla de Meta va en minúsculas y con guion bajo.']);
        foreach ($data['templates'] as $id => $t) {
            $tpl = MessageTemplate::find($id);
            if (! $tpl) {
                continue;
            }
            $tpl->fill(['body' => trim($t['body']), 'meta_template' => $t['meta_template'] ?? null, 'meta_language' => $t['meta_language'] ?? 'es',
                'auto' => $tpl->key === 'en_camino' && (bool) ($t['auto'] ?? false), 'active' => (bool) ($t['active'] ?? false),
                'updated_by' => $request->user()->id])->save();
        }
        $audit->record('integrations.whatsapp_templates', $request->user(), null, null, ['templates' => count($data['templates'])]);

        return back()->with('status', 'Plantillas guardadas.');
    }

    public function test(Request $request): RedirectResponse
    {
        $data = $request->validate(['to' => ['required', 'string', 'max:30']]);
        $to = WhatsAppClient::normalize($data['to']);
        if (! $to || ! $this->whatsapp->enabled()) {
            return back()->withErrors(['to' => ! $to ? 'Número no válido.' : 'Active y configure la API primero.']);
        }
        // La prueba usa la plantilla «hello_world» que Meta crea en toda cuenta nueva
        $r = $this->whatsapp->sendTemplate($to, 'hello_world', 'en_US');
        MessageLog::create(['mode' => 'api', 'recipient' => $to, 'template_key' => 'prueba', 'body' => 'hello_world',
            'status' => $r['ok'] ? 'sent' : 'failed', 'provider_id' => $r['id'], 'error' => $r['error'], 'user_id' => $request->user()->id]);

        return $r['ok'] ? back()->with('status', 'Meta aceptó el mensaje de prueba.') : back()->withErrors(['to' => 'WhatsApp: '.$r['error']]);
    }

    /** Mensaje al cliente de una orden (oficina). */
    public function order(Request $request, WorkOrder $order): RedirectResponse
    {
        return $this->send($request, fn (string $key, ?string $body, string $mode) => $this->messages->forOrder($request->user(), $order->loadMissing('technician'), $key, $body, $mode));
    }

    /** Mensaje a quien escribió desde el sitio público. */
    public function siteRequest(Request $request, SiteRequest $siteRequest): RedirectResponse
    {
        return $this->send($request, fn (string $key, ?string $body, string $mode) => $this->messages->forRequest($request->user(), $siteRequest, $key, $body, $mode));
    }

    private function send(Request $request, \Closure $deliver): RedirectResponse
    {
        $data = $request->validate([
            'template' => ['required', 'string', Rule::exists('message_templates', 'key')],
            'body' => ['nullable', 'string', 'max:1000'],
            'mode' => ['required', Rule::in(['link', 'api'])],
        ]);
        $body = isset($data['body']) && trim($data['body']) !== '' ? trim($data['body']) : null;
        try {
            $r = $deliver($data['template'], $body, $data['mode']);
        } catch (AccessControlException $e) {
            return back()->withErrors(['whatsapp' => $e->getMessage()]);
        }
        if ($r['mode'] === 'link') {
            return redirect()->away($r['url']);
        }

        return $r['ok'] ? back()->with('status', $r['message']) : back()->withErrors(['whatsapp' => $r['message']]);
    }
}
