<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** 2.36 · Flota en uso: el técnico entra a la app en un teléfono de la empresa (etiqueta de Kamsys MDM) y la oficina lo ve. */
class FleetInUseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tech(string $first): User
    {
        $e = Employee::factory()->create(['first_name' => $first, 'last_name' => 'Técnico', 'hire_date' => '2025-01-01']);
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => $e->id])->save();

        return $u->fresh();
    }

    public function test_office_sees_which_fleet_each_technician_is_using(): void
    {
        Carbon::setTestNow('2026-12-14 08:02:00');
        $juan = $this->tech('Juan');
        $pedro = $this->tech('Pedro');
        $sec = $this->userWithRoles('secretaria');

        $token = $this->postJson('/api/mobile/v1/login', ['username' => $juan->username, 'password' => self::PASSWORD, 'device_name' => 'Samsung A15',
            'fleet_label' => 'Flota 809-555-0112'])->assertCreated()->json('token');
        $this->assertSame(['Flota 809-555-0112', '08:02'], [$juan->employee->fresh()->fleet_label, $juan->employee->fresh()->fleet_at->format('H:i')]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'fleet.in_use']);

        $this->actingAs($sec)->get(route('orders.brigades'))->assertOk()->assertSee('Flotas en uso hoy')
            ->assertSee('Juan Técnico')->assertSee('flota Flota 809-555-0112')->assertSee('data-fleet="Flota 809-555-0112 · desde las 08:02 AM"', false);
        $this->getJson(route('orders.alerts'))->assertOk()->assertJsonPath('fleet.0.name', 'Juan Técnico')->assertJsonPath('fleet.0.label', 'Flota 809-555-0112');

        // Pedro entra luego en el mismo teléfono: la flota pasa a él
        Carbon::setTestNow('2026-12-14 13:15:00');
        $this->flushHeaders();
        $this->postJson('/api/mobile/v1/login', ['username' => $pedro->username, 'password' => self::PASSWORD, 'device_name' => 'Samsung A15'],
            ['X-KN-Fleet' => 'Flota 809-555-0112'])->assertCreated();
        $this->assertNull($juan->employee->fresh()->fleet_label);
        $this->assertSame('Flota 809-555-0112', $pedro->employee->fresh()->fleet_label);

        // Juan sigue con su sesión pero ahora en otra flota (la app manda la etiqueta en cada uso)
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-KN-Fleet' => 'Flota 809-555-0199'])->getJson('/api/mobile/v1/me')->assertOk();
        $this->assertSame('Flota 809-555-0199', $juan->employee->fresh()->fleet_label);

        // al día siguiente ya no se muestra la de ayer
        Carbon::setTestNow('2026-12-15 07:00:00');
        $this->flushHeaders();
        $this->actingAs($sec)->get(route('orders.brigades'))->assertDontSee('flota Flota 809-555-0199');
    }
}
