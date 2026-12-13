<?php

namespace App\Integration\Mail;

use App\Models\IntegrationSetting;
use Illuminate\Support\Facades\Log;

/**
 * 2.39 · Servidor de correo (SMTP) configurable en Configuraciones → Correo electrónico. Cuando está activo, todo el correo
 * del portal (comprobantes de pago, cierre diario, avisos de flotilla…) sale por ese servidor; si no, se usa el .env (MAIL_MAILER).
 * La contraseña se guarda cifrada con la APP_KEY y nunca se vuelve a mostrar.
 */
class MailSettings
{
    public const KEY = 'mail';

    public const ENCRYPTIONS = ['tls' => 'STARTTLS (normalmente puerto 587)', 'ssl' => 'SSL/TLS directo (normalmente puerto 465)'];

    public static function settings(): IntegrationSetting
    {
        return IntegrationSetting::for(self::KEY);
    }

    public static function enabled(?IntegrationSetting $s = null): bool
    {
        $s ??= self::settings();

        return $s->is_enabled && $s->option('host') && $s->option('from_address');
    }

    /**
     * Pone la configuración guardada en config('mail…') antes de crear el «mailer». Se llama al resolver el gestor de correo
     * (AppServiceProvider) y otra vez tras guardar o probar. Sin tabla o sin configuración, no toca nada.
     */
    public static function apply(): bool
    {
        try {
            $s = self::settings();
        } catch (\Throwable $e) {
            return false;   // p. ej. antes de las migraciones
        }
        if (! self::enabled($s)) {
            return false;
        }
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => [
                'transport' => 'smtp',
                'scheme' => $s->option('encryption') === 'ssl' ? 'smtps' : 'smtp',
                'host' => (string) $s->option('host'),
                'port' => (int) $s->option('port', 587),
                'username' => $s->option('username') ?: null,
                'password' => (string) $s->secret !== '' ? (string) $s->secret : null,
                'timeout' => 20,
                'local_domain' => null,
            ],
            'mail.from' => ['address' => (string) $s->option('from_address'), 'name' => (string) ($s->option('from_name') ?: config('portalkn.company.name', 'Portal KN'))],
        ]);
        if ($s->option('reply_to')) {
            config(['mail.reply_to' => ['address' => (string) $s->option('reply_to'), 'name' => (string) ($s->option('from_name') ?: '')]]);
        }

        return true;
    }

    /** Vuelve a leer la configuración y descarta el «mailer» ya creado (después de guardar). */
    public static function reload(): void
    {
        self::apply();
        try {
            app('mail.manager')->purge('smtp');
            app('mail.manager')->purge();
        } catch (\Throwable $e) {
            Log::debug('Portal KN correo: '.$e->getMessage());
        }
    }
}
