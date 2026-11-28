<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Holiday;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2.15 · Lista para producción y feriados oficiales cargados. */
class ProductionReadinessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    public function test_readiness_page_command_and_holidays(): void
    {
        $this->assertSame(12, Holiday::whereYear('date', 2027)->count());
        $this->assertTrue(Holiday::whereDate('date', '2027-01-04')->exists());   // Reyes trasladado
        $this->assertTrue(Holiday::whereDate('date', '2026-12-25')->exists());

        Employee::factory()->create(['document_number' => null, 'status' => 'active']);
        config(['portalkn.sicf.base_url' => null]);
        $this->actingAs($this->userWithRoles('gerente'))->get(route('admin.readiness'))->assertForbidden();
        $this->actingAs($this->userWithRoles('superusuario'))->get(route('admin.readiness'))->assertOk()
            ->assertSee('Lista para producción')->assertSee('sin cédula')->assertSee('Falta SICF_API_URL');
        $this->artisan('portalkn:preflight')->assertFailed();
        config(['portalkn.sicf.base_url' => 'http://sicf.test', 'portalkn.sicf.outbound_secret' => str_repeat('k', 40), 'app.debug' => false]);
        \App\Models\IntegrationSetting::for('domisp')->fill(['is_enabled' => true])->save();
        $this->artisan('portalkn:preflight')->assertSuccessful();
    }
}
