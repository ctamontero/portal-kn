<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 2.49 · motor del acceso facial (las pruebas lo reemplazan por uno simulado)
        $this->app->bind(\App\Domain\Identity\Face\FaceEngine::class, \App\Domain\Identity\Face\PythonFaceEngine::class);
    }

    public function boot(): void
    {
        // Hora local de la empresa para registros y pantallas.
        $timezone = (string) config('portalkn.timezone', 'UTC');
        config(['app.timezone' => $timezone]);
        date_default_timezone_set($timezone);

        // Conexión de solo lectura a la BD legada (misma instancia de BD, otra base).
        $default = config('database.default');
        if (config('portalkn.legacy.database')) {
            config(['database.connections.legacy' => array_merge(config("database.connections.{$default}"), [
                'database' => config('portalkn.legacy.database'),
                'prefix' => (string) config('portalkn.legacy.prefix'),
            ])]);
        }

        // 2.51 · hora de inicio de la sesión web (una salida automática posterior la cierra)
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($e) {
            if ($e->guard === 'web' && app()->bound('session.store') && request()->hasSession()) {
                request()->session()->put('kn_login_at', now()->getTimestamp());
            }
        });

        // Los permisos del portal se usan también como Gates: @can('users.manage')
        Gate::before(fn (User $user, string $ability) => $user->hasPermission($ability) ? true : null);

        Paginator::useBootstrapFive();

        // 2.42 · KN Chat: cada cambio de la orden aparece en su conversación
        \App\Models\WorkOrderEvent::created(fn ($e) => app(\App\Domain\Chat\OrderChat::class)->onEvent($e));

        // 2.39 · El servidor de correo de Configuraciones (si está activo) manda sobre el .env
        $this->app->afterResolving('mail.manager', fn () => \App\Integration\Mail\MailSettings::apply());
    }
}
