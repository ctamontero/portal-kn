<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

/**
 * Base legada simulada dentro de la base de pruebas con prefijo lg_
 * (mismas columnas que el portal de HostGator).
 */
trait LegacyFixture
{
    protected function createLegacyFixture(): void
    {
        $default = config('database.default');
        config(['database.connections.legacy' => array_merge(config("database.connections.{$default}"), ['prefix' => 'lg_'])]);
        DB::purge('legacy');
        $this->dropLegacyFixture();

        $schema = Schema::connection('legacy');
        $schema->create('employees', function (Blueprint $t) {
            $t->id();
            $t->string('employee_code')->nullable();
            $t->string('first_name');
            $t->string('last_name');
            $t->string('document_type')->nullable();
            $t->string('document_number')->nullable();
            $t->string('phone')->nullable();
            $t->string('physical_address')->nullable();
            $t->string('email')->nullable();
            $t->string('position_title')->nullable();
            $t->string('department')->nullable();
            $t->date('hire_date')->nullable();
            $t->string('employment_status')->default('active');
        });
        $schema->create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug');
        });
        $schema->create('users', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('employee_id')->nullable();
            $t->string('username');
            $t->string('email')->nullable();
            $t->string('password_hash');
            $t->string('status');
            $t->boolean('must_change_password')->default(false);
            $t->timestamp('password_changed_at')->nullable();
            $t->timestamp('last_login_at')->nullable();
        });
        $schema->create('user_roles', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('role_id');
        });

        $legacy = DB::connection('legacy');
        $legacy->table('employees')->insert([
            ['id' => 1, 'employee_code' => 'GER-001', 'first_name' => 'MARÍA', 'last_name' => 'PÉREZ DE LOS SANTOS', 'document_type' => 'cedula', 'document_number' => '001-1234567-8',
                'phone' => '8095550001', 'physical_address' => 'Andrés, Boca Chica', 'email' => 'MARIA@example.com', 'position_title' => 'GERENTE / ADMINISTRADOR', 'department' => 'GERENCIA', 'hire_date' => null, 'employment_status' => 'active'],
            ['id' => 2, 'employee_code' => '103', 'first_name' => 'juan', 'last_name' => 'gómez', 'document_type' => 'cedula', 'document_number' => '40212345678',
                'phone' => null, 'physical_address' => null, 'email' => null, 'position_title' => 'TECNICO', 'department' => 'OPERATIVA', 'hire_date' => '2023-10-10', 'employment_status' => 'inactive'],
            ['id' => 3, 'employee_code' => null, 'first_name' => 'Ana', 'last_name' => 'Sin Usuario', 'document_type' => 'cedula', 'document_number' => null,
                'phone' => null, 'physical_address' => null, 'email' => null, 'position_title' => null, 'department' => null, 'hire_date' => null, 'employment_status' => 'active'],
        ]);
        $legacy->table('roles')->insert([
            ['id' => 1, 'name' => 'Gerente', 'slug' => 'gerente'],
            ['id' => 5, 'name' => 'Técnico', 'slug' => 'tecnico'],
            ['id' => 6, 'name' => 'Superusuario', 'slug' => 'superusuario'],
            ['id' => 11, 'name' => 'ACCESO MARIA', 'slug' => 'usuario-1'],
        ]);
        $legacy->table('users')->insert([
            ['id' => 1, 'employee_id' => 1, 'username' => 'Maria.Perez', 'email' => 'MARIA@example.com', 'password_hash' => Hash::make('Secreta-2025'), 'status' => 'active', 'must_change_password' => 0, 'password_changed_at' => null, 'last_login_at' => null],
            ['id' => 2, 'employee_id' => 2, 'username' => 'juan', 'email' => null, 'password_hash' => Hash::make('Otra-2025'), 'status' => 'blocked', 'must_change_password' => 1, 'password_changed_at' => null, 'last_login_at' => null],
        ]);
        $legacy->table('user_roles')->insert([['user_id' => 1, 'role_id' => 6], ['user_id' => 1, 'role_id' => 11], ['user_id' => 2, 'role_id' => 5]]);
    }

    protected function dropLegacyFixture(): void
    {
        foreach (['user_roles', 'users', 'roles', 'employees'] as $table) {
            Schema::connection('legacy')->dropIfExists($table);
        }
    }
}
