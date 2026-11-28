<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\EmployeeLocation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** 2.15 · Recorrido del técnico: paradas con su tiempo, ruta y exportación en un solo KML con visita guiada. */
class RouteHistoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Carbon::setTestNow('2026-11-25 18:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function at(Employee $e, string $time, float $lat, float $lng): void
    {
        EmployeeLocation::create(['employee_id' => $e->id, 'source' => 'periodic', 'latitude' => $lat, 'longitude' => $lng, 'accuracy' => 15,
            'recorded_at' => Carbon::parse('2026-11-25 '.$time)]);
    }

    public function test_stops_route_and_guided_tour_export(): void
    {
        $e = Employee::factory()->create(['first_name' => 'Juan', 'last_name' => 'Pérez']);
        // parada 1: 08:00–08:30 (oficina); traslado; parada 2: 09:00–09:15 (cliente); otro punto suelto
        foreach (['08:00', '08:05', '08:10', '08:15', '08:20', '08:25', '08:30'] as $i => $t) {
            $this->at($e, $t, 18.4300 + ($i % 2) * 0.0001, -69.6300);
        }
        $this->at($e, '08:40', 18.4400, -69.6200);
        $this->at($e, '08:50', 18.4500, -69.6100);
        foreach (['09:00', '09:05', '09:10', '09:15'] as $t) {
            $this->at($e, $t, 18.4600, -69.6000);
        }
        $this->at($e, '09:30', 18.4700, -69.5900);
        $this->at($e, '07:00', 18.40, -69.60);   // otro día no entra
        EmployeeLocation::where('recorded_at', '2026-11-25 07:00:00')->update(['recorded_at' => '2026-11-24 07:00:00']);

        $url = route('people.employees.route', $e);
        $this->actingAs($this->userWithRoles('tecnico'))->get($url)->assertForbidden();
        $office = $this->userWithRoles('gerente');
        $this->actingAs($office)->get($url)->assertOk()->assertSee('Exportar visita guiada (KML)')->assertSee('Paradas de 10 min o más')
            ->assertSee('30 min')->assertSee('15 min');
        $this->get($url.'?parada=20')->assertOk()->assertSee('Paradas de 20 min o más');

        $res = $this->get($url.'?fecha=2026-11-25&parada=10&formato=kml')->assertOk();
        $this->assertStringContainsString('application/vnd.google-earth.kml+xml', $res->headers->get('Content-Type'));
        $this->assertStringContainsString('recorrido-juan-perez-20261125.kml', $res->headers->get('Content-Disposition'));
        $kml = $res->getContent();
        $xml = simplexml_load_string($kml);
        $this->assertNotFalse($xml);
        $this->assertStringContainsString('<gx:Tour><name>Visita guiada</name>', $kml);
        $this->assertSame(2, substr_count($kml, '<Placemark id="p'));
        $this->assertSame(14, substr_count($kml, '<gx:coord>'));
        $this->assertStringContainsString('1. 30 min', $kml);
        $this->assertDatabaseHas('audit_logs', ['action' => 'locations.route_exported']);

        // sin ubicaciones en la fecha
        $this->get($url.'?fecha=2026-11-20')->assertOk()->assertSee('No hay ubicaciones');
    }
}
