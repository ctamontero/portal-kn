<?php

namespace Tests;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public const PASSWORD = 'Clave-Prueba-2026';

    /**
     * Candado: las pruebas borran y recrean tablas. Si por error la configuración
     * apunta a otra base (p. ej. config cacheada con portal_kn o la del SICF), se detienen
     * antes de que RefreshDatabase toque nada.
     */
    public function createApplication()
    {
        $app = parent::createApplication();
        $config = $app['config'];
        $database = (string) $config->get('database.connections.'.$config->get('database.default').'.database');
        if (! str_ends_with($database, '_testing')) {
            fwrite(STDERR, "\nPRUEBAS DETENIDAS: la base configurada es «{$database}», no una *_testing. Ejecute php artisan config:clear.\n");
            exit(1);
        }

        return $app;
    }

    /** Siembra permisos y roles de puesto (lo hace cada prueba que lo necesite). */
    protected function seedAccess(): void
    {
        $this->seed(AccessControlSeeder::class);
    }

    /** Crea un usuario con los roles dados (sin pasar por las reglas: es preparación de la prueba). */
    protected function userWithRoles(string ...$roles): User
    {
        $user = User::factory()->create();
        foreach ($roles as $slug) {
            $user->roles()->attach(Role::where('slug', $slug)->value('id'), ['granted_at' => now()]);
        }

        return $user->fresh();
    }
}
