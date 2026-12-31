<?php

namespace Tests\Feature;

use App\Domain\Ftth\FtthService;
use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2.27 · Dashboard FTTH (documentación + registro) y acceso https por Tailscale. */
class FtthDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    private function tech(): User
    {
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => Employee::factory()->create()->id])->save();

        return $u->fresh();
    }

    public function test_dashboard_builds_the_hierarchy_capacity_and_zones_from_what_was_registered(): void
    {
        $boss = $this->userWithRoles('superusuario');   // 2.53 · el dashboard es solo para superusuarios
        $this->actingAs($boss);
        $reg = fn (array $b) => $this->postJson(route('ftth.register.store'), $b)->assertCreated()->json('id');

        $noc = $reg(['type' => 'central', 'code' => 'NOC', 'name' => 'Kamsys Network', 'latitude' => 18.4500, 'longitude' => -69.6000]);
        $rack = $reg(['type' => 'rack', 'code' => 'RK-1', 'name' => 'Rack principal', 'latitude' => 18.4500, 'longitude' => -69.6000]);
        $olt = $reg(['type' => 'olt', 'code' => 'OLT-1', 'name' => 'OLT ZTE C300', 'latitude' => 18.4500, 'longitude' => -69.6000, 'total_ports' => 1024]);
        $srv = $reg(['type' => 'equipo', 'code' => 'CCR-1', 'name' => 'CCR2116 Core', 'latitude' => 18.4500, 'longitude' => -69.6000]);
        $odf = $reg(['type' => 'odf', 'code' => 'ODF-1', 'latitude' => 18.45002, 'longitude' => -69.60002]);
        $ce = $reg(['type' => 'mufa', 'code' => 'CE-01', 'latitude' => 18.4520, 'longitude' => -69.6000]);
        $cd = $reg(['type' => 'distribucion', 'code' => 'CD-01', 'latitude' => 18.4540, 'longitude' => -69.6000, 'total_ports' => 16]);
        $nap = $reg(['type' => 'nap', 'code' => 'NAP-001', 'latitude' => 18.4560, 'longitude' => -69.6000, 'total_ports' => 16, 'address' => 'Av. Principal Mz. B Lt. 12']);
        $loose = $reg(['type' => 'nap', 'code' => 'NAP-SUELTA', 'latitude' => 18.4700, 'longitude' => -69.6200]);
        $reg(['type' => 'poste', 'code' => 'P-015', 'latitude' => 18.45201, 'longitude' => -69.60001]);
        // fibras: ODF → caja de empalme → caja de distribución → NAP
        $reg(['type' => 'cable', 'fiber_count' => 96, 'points' => [[18.45002, -69.60002], [18.4520, -69.6000]]]);
        $reg(['type' => 'cable', 'fiber_count' => 24, 'points' => [[18.4520, -69.6000], [18.4540, -69.6000]]]);
        $reg(['type' => 'cable', 'fiber_count' => 2, 'points' => [[18.4540, -69.6000], [18.4560, -69.6000]]]);
        // un cliente en el puerto 5 de la NAP y una zona de cobertura
        app(FtthService::class)->connect($boss, FtthElement::find($nap), 5, '7788', 'Juan Pérez', null, null, true);
        app(FtthService::class)->saveElement($boss, ['type' => 'cobertura', 'name' => 'Zona 1', 'status' => 'active',
            'geometry' => json_encode([[[18.44, -69.61], [18.44, -69.59], [18.46, -69.59], [18.46, -69.61]]])]);
        // ya no hay menú «Documentación de la red» ni «Registrar en la red»: uno solo
        $this->get(route('dashboard'))->assertOk()->assertSee('Dashboard FTTH')->assertDontSee('>Registrar en la red<', false);
        $this->get(route('ftth.docs'))->assertRedirect(route('ftth.dashboard'));
        $this->get(route('ftth.dashboard'))->assertOk()->assertSee('Dashboard de Documentación de la Red')->assertSee('ftth-dashboard.js', false);

        $d = $this->getJson(route('ftth.dashboard.data'))->assertOk()->json();
        $this->assertSame(['central' => 1, 'rack' => 1, 'equipo' => 2, 'odf' => 1, 'mufa' => 1, 'distribucion' => 1, 'nap' => 2, 'clientes' => 1], $d['kpis']);
        $by = collect($d['items'])->keyBy(fn ($i) => $i['k'] === 'e' ? $i['eid'] : $i['id']);
        $this->assertSame($noc, $by[$rack]['pa']);
        $this->assertSame($rack, $by[$olt]['pa']);
        $this->assertSame($rack, $by[$srv]['pa']);
        $this->assertSame($rack, $by[$odf]['pa']);
        $this->assertSame($odf, $by[$ce]['pa']);
        $this->assertSame($ce, $by[$cd]['pa']);
        $this->assertSame($cd, $by[$nap]['pa']);
        $this->assertNull($by[$loose]['pa']);
        $this->assertSame('NAP-'.str_pad((string) $nap, 4, '0', STR_PAD_LEFT), $by[$nap]['id']);
        $this->assertSame(['16 puertos', 16, 0, 'disponible'], [$by[$cd]['cap'], $by[$cd]['capn'], $by[$cd]['used'], $by[$cd]['st']]);
        $this->assertSame([1, 'activo', 'Av. Principal Mz. B Lt. 12', 'Zona 1', 'P1 – P16'], [$by[$nap]['clients'], $by[$nap]['st'], $by[$nap]['loc'], $by[$nap]['zone'], $by[$nap]['ports']]);
        $this->assertSame('Zona 1 - Poste P-015', $by[$ce]['loc']);
        $this->assertSame('96 hilos', $by[$odf]['cap']);
        $client = collect($d['items'])->firstWhere('k', 'p');
        $this->assertSame(['cliente', $nap, 'Juan Pérez', 'NAP-001 (P05)', 'uso'], [$client['t'], $client['pa'], $client['name'], $client['to'], $client['st']]);
        $this->assertSame([['Zona 1', 1]], collect($d['zones'])->map(fn ($z) => [$z['name'], $z['clients']])->all());
        $this->assertCount(3, $d['cables']);

        // «pertenece a» se puede fijar a mano desde el dashboard
        $this->putJson(route('ftth.register.update', $loose), ['parent_id' => $cd])->assertOk();
        $d = $this->getJson(route('ftth.dashboard.data'))->json();
        $this->assertSame($cd, collect($d['items'])->firstWhere('eid', $loose)['pa']);
        $this->putJson(route('ftth.register.update', $loose), ['parent_id' => $loose])->assertStatus(422);

        // el técnico (solo registra) entra; quien no tiene nada de FTTH, no
        // 2.28 · solo superusuarios y gerencia; el técnico ve el Mapa FTTH (sin el dashboard en el menú)
        $this->actingAs($this->tech())->get(route('ftth.dashboard'))->assertForbidden();
        $this->actingAs($this->tech())->getJson(route('ftth.dashboard.data'))->assertForbidden();
        $this->actingAs($this->tech())->get(route('ftth.map'))->assertOk()->assertDontSee('Dashboard FTTH')->assertDontSee('Mapeo de elementos FTTH');
        $this->actingAs($this->userWithRoles())->get(route('ftth.dashboard'))->assertForbidden();
        $this->actingAs($this->userWithRoles('asistente'))->get(route('ftth.dashboard'))->assertForbidden();
        $this->actingAs($this->userWithRoles('superusuario'))->get(route('ftth.dashboard'))->assertOk();
        // 2.53 · la gerencia ya no lo ve (ni en el menú)
        $gte = $this->userWithRoles('gerente');
        $this->actingAs($gte)->get(route('ftth.dashboard'))->assertForbidden();
        $this->actingAs($gte)->get(route('ftth.docs.manage'))->assertForbidden();
        $this->actingAs($gte)->get(route('ftth.map'))->assertOk()->assertDontSee('Dashboard FTTH');
        // el editor dentro del dashboard (sección «Mapa de red») no repite el enlace de regreso
        $this->actingAs($boss)->get(route('ftth.register', ['embed' => 1]))->assertOk()->assertDontSee('‹ Dashboard')->assertSee('ftth-export.js', false);
        $this->get(route('ftth.register'))->assertOk()->assertSee('‹ Dashboard');
    }

    public function test_http_visitors_from_tailscale_are_sent_to_https_only_when_it_was_published(): void
    {
        config(['portalkn.secure_url' => 'https://sicf-stg.tail2a78d5.ts.net/portal']);
        $ts = ['REMOTE_ADDR' => '100.101.20.30'];
        $lan = ['REMOTE_ADDR' => '192.168.25.40'];

        // sin publicar (por omisión): nada cambia
        config(['portalkn.force_https' => 'no']);
        $this->withServerVariables($ts)->get('/login')->assertOk();

        config(['portalkn.force_https' => 'tailscale']);
        $this->withServerVariables($ts)->get('/login?x=1')->assertRedirect('https://sicf-stg.tail2a78d5.ts.net/portal/login?x=1');
        $this->withServerVariables($lan)->get('/login')->assertOk();                                       // la red local sigue igual
        $this->withServerVariables($ts)->post('/login', [])->assertStatus(302);   // un formulario no se desvía
        $this->assertStringNotContainsString('ts.net', (string) $this->withServerVariables($ts)->post('/login', [])->headers->get('Location'));
        $this->withServerVariables($ts)->getJson('/api/mobile/v1/profile')->assertStatus(401);             // la API, nunca
        $this->withServerVariables($ts)->withHeader('User-Agent', 'Mozilla/5.0 KamsysAgents/1.11.0')->get('/login')->assertOk();
        $this->flushHeaders();
        config(['portalkn.force_https' => 'todos']);
        $this->withServerVariables($lan)->get('/login')->assertRedirect('https://sicf-stg.tail2a78d5.ts.net/portal/login');

        // ya por https (Tailscale entrega con el nombre .ts.net): no hay bucle y los enlaces salen en https
        $this->withServerVariables($ts)->get('http://sicf-stg.tail2a78d5.ts.net/login')->assertOk()->assertSee('https://sicf-stg.tail2a78d5.ts.net', false);
    }
}
