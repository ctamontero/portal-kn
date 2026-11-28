<?php

namespace Tests\Feature;

use App\Domain\Ftth\FtthService;
use App\Models\SiteRequest;
use App\Models\SiteSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2.11 · Fase 10: sitio público, cobertura sin revelar la red y solicitudes que llegan a la oficina. */
class SiteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    private function publish(): void
    {
        $this->actingAs($this->userWithRoles('gerente'))->put(route('site.admin.settings.update'), [
            'enabled' => 1, 'company' => 'Kamsys Network', 'tagline' => 'Fibra óptica en Andrés y Boca Chica', 'phone' => '809-555-0100',
            'whatsapp' => '829-555-0101', 'plans' => [['name' => 'Hogar 60', 'speed' => '60 Mbps', 'price' => 'RD$ 1,500/mes', 'features' => 'Wi-Fi incluido'],
                ['name' => '', 'speed' => '', 'price' => '', 'features' => '']],
        ])->assertSessionHasNoErrors();
        $this->app["auth"]->forgetGuards();
    }

    public function test_site_is_private_until_published(): void
    {
        $this->get(route('site.home'))->assertNotFound();
        $manager = $this->userWithRoles('gerente');
        $this->actingAs($manager)->get(route('site.home'))->assertOk()->assertSee('Vista previa');
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('site.admin.settings'))->assertForbidden();
        $this->actingAs($manager)->get(route('site.admin.settings'))->assertOk();
        $this->app["auth"]->forgetGuards();

        $this->publish();
        $this->assertTrue(SiteSetting::current()->enabled);
        $this->assertCount(1, SiteSetting::current()->content['plans']);
        $this->get(route('site.home'))->assertOk()->assertSee('Fibra óptica en Andrés y Boca Chica')->assertSee('Hogar 60')
            ->assertSee('RD$ 1,500/mes')->assertSee('wa.me/18295550101', false)->assertDontSee('Vista previa');
    }

    public function test_public_coverage_hides_network_details(): void
    {
        $this->publish();
        app(FtthService::class)->saveElement($this->userWithRoles('gerente'), ['type' => 'nap', 'code' => 'NAP-SECRETA', 'status' => 'active',
            'latitude' => 18.45, 'longitude' => -69.60, 'total_ports' => 8]);
        $this->app["auth"]->forgetGuards();

        $json = $this->postJson(route('site.coverage'), ['lat' => 18.4505, 'lng' => -69.60])->assertOk()
            ->assertJsonPath('status', 'available')->assertJsonPath('available', true)->json();
        $this->assertSame(['status', 'available', 'message'], array_keys($json));
        $this->assertStringNotContainsString('NAP-SECRETA', json_encode($json));
        $this->postJson(route('site.coverage'), ['lat' => 18.70, 'lng' => -69.60])->assertJsonPath('status', 'outside');
        $this->postJson(route('site.coverage'), ['lat' => 200, 'lng' => 0])->assertUnprocessable();
    }

    public function test_requests_reach_the_office(): void
    {
        $this->publish();
        $this->post(route('site.submit'), ['kind' => 'service', 'name' => 'Pedro Martínez', 'phone' => '809-555-0199', 'address' => 'Calle 5, Andrés',
            'plan' => 'Hogar 60', 'latitude' => 18.70, 'longitude' => -69.60])->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('site_sent', 'WEB-00001');
        $req = SiteRequest::firstOrFail();
        $this->assertSame('outside', $req->coverage);
        $this->assertSame('new', $req->status);

        // Robots (campo trampa) y datos malos
        $this->post(route('site.submit'), ['kind' => 'service', 'name' => 'Spam', 'phone' => '8095550000', 'website' => 'http://spam'])->assertRedirect();
        $this->post(route('site.submit'), ['kind' => 'service', 'name' => 'A', 'phone' => 'abc'])->assertSessionHasErrors(['name', 'phone']);
        $this->assertSame(1, SiteRequest::count());

        $office = $this->userWithRoles('secretaria');
        $this->actingAs($office)->get(route('site.requests.index'))->assertOk()->assertSee('WEB-00001')->assertSee('Sin red cerca');
        $this->actingAs($office)->get(route('site.requests.show', $req))->assertOk()->assertSee('Pedro Martínez')->assertSee('WhatsApp al cliente');
        $this->actingAs($office)->put(route('site.requests.update', $req), ['status' => 'contacted', 'notes' => 'Llamar el lunes'])->assertSessionHasNoErrors();
        $this->assertSame('contacted', $req->fresh()->status);
        $this->assertSame($office->id, $req->fresh()->handled_by);
        $r = $this->actingAs($office)->post(route('site.requests.whatsapp', $req), ['template' => 'solicitud', 'mode' => 'link']);
        $this->assertStringStartsWith('https://wa.me/18095550199?text=Hola%20Pedro', $r->headers->get('Location'));
        $this->actingAs($this->userWithRoles('tecnico'))->get(route('site.requests.index'))->assertForbidden();
    }
}
