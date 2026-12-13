<?php

namespace App\Http\Controllers\Messaging;

use App\Domain\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Integration\Mail\MailSettings;
use App\Models\PayslipMail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** 2.39 · Configuraciones → Correo electrónico: servidor SMTP del portal, prueba de envío y últimos envíos. */
class MailSettingsController extends Controller
{
    public function edit(): View
    {
        return view('messaging.mail', [
            'settings' => MailSettings::settings(),
            'ready' => MailSettings::enabled(),
            'recent' => PayslipMail::with('employee')->latest('id')->limit(15)->get(),
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['boolean'],
            'host' => ['nullable', 'string', 'max:190', 'regex:/^[A-Za-z0-9.\-]+$/'],
            'port' => ['required', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(array_keys(MailSettings::ENCRYPTIONS))],
            'username' => ['nullable', 'string', 'max:190'],
            'password' => ['nullable', 'string', 'max:500'],
            'from_address' => ['nullable', 'email', 'max:190'],
            'from_name' => ['nullable', 'string', 'max:120'],
            'reply_to' => ['nullable', 'email', 'max:190'],
        ], ['host.regex' => 'Escriba solo el nombre del servidor, p. ej. smtp.gmail.com o mail.suempresa.com.']);
        if (($data['enabled'] ?? false) && (! ($data['host'] ?? null) || ! ($data['from_address'] ?? null))) {
            return back()->withInput()->withErrors(['host' => 'Para activarlo hacen falta el servidor y el correo remitente.']);
        }
        $s = MailSettings::settings();
        $before = ['enabled' => $s->is_enabled] + ($s->config ?? []);
        $s->is_enabled = (bool) ($data['enabled'] ?? false);
        $s->config = ['host' => $data['host'] ?? null, 'port' => (int) $data['port'], 'encryption' => $data['encryption'], 'username' => $data['username'] ?? null,
            'from_address' => $data['from_address'] ?? null, 'from_name' => $data['from_name'] ?? null, 'reply_to' => $data['reply_to'] ?? null];
        if ($request->boolean('clear_password')) {
            $s->secret = null;
        } elseif ($data['password'] ?? null) {
            $s->secret = $data['password'];
        }
        $s->updated_by = $request->user()->id;
        $s->save();
        MailSettings::reload();
        $audit->record('integrations.mail_updated', $request->user(), $s, $before, ['enabled' => $s->is_enabled] + $s->config
            + ['password_changed' => (bool) ($data['password'] ?? null) || $request->boolean('clear_password')]);

        return back()->with('status', 'Configuración del correo guardada.');
    }

    public function test(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['to' => ['required', 'email', 'max:190']]);
        if (! MailSettings::enabled()) {
            return back()->withErrors(['to' => 'Active y configure el servidor primero.']);
        }
        MailSettings::reload();
        try {
            Mail::raw("Este es un correo de prueba del Portal KN.\n\nSi lo recibió, el servidor de correo está bien configurado y el portal ya puede enviar los comprobantes de pago y demás avisos.",
                fn ($m) => $m->to($data['to'])->subject('Prueba de correo · Portal KN'));
        } catch (\Throwable $e) {
            Log::warning('Portal KN prueba de correo: '.$e->getMessage());

            return back()->withErrors(['to' => 'No se pudo enviar: '.mb_substr($e->getMessage(), 0, 300)]);
        }
        $audit->record('integrations.mail_tested', $request->user(), null, null, ['to' => $data['to']]);

        return back()->with('status', 'Correo de prueba enviado a '.$data['to'].'. Revise la bandeja de entrada (y el correo no deseado).');
    }
}
