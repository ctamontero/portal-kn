<?php

namespace Tests\Feature;

use App\Domain\Messaging\MessageService;
use App\Domain\Orders\WorkOrderService;
use App\Integration\WhatsApp\WhatsAppClient;
use App\Models\Employee;
use App\Models\IntegrationSetting;
use App\Models\MessageLog;
use App\Models\MessageTemplate;
use App\Models\WorkOrder;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 2.11 · Fase 8: WhatsApp a clientes (abrir WhatsApp o Cloud API), plantillas, bitácora y aviso «En camino». */
class WhatsAppTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
        MessageService::ensureDefaults();
    }

    private function configureApi(): void
    {
        $s = IntegrationSetting::for('whatsapp');
        $s->fill(['is_enabled' => true, 'config' => ['phone_number_id' => '1234567890', 'graph_version' => 'v23.0']]);
        $s->secret = 'EAAtoken-de-prueba-de-whatsapp';
        $s->save();
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.PRUEBA']]])]);
    }

    public function test_numbers_and_templates(): void
    {
        $this->assertSame('18095550142', WhatsAppClient::normalize('809-555-0142'));
        $this->assertSame('18295550142', WhatsAppClient::normalize('+1 (829) 555-0142'));
        $this->assertNull(WhatsAppClient::normalize('555-01'));
        $order = WorkOrder::factory()->create(['client_name' => 'ANA MARÍA REYES', 'code' => 'OT-00077']);
        $text = MessageTemplate::where('key', 'en_camino')->first()->render(MessageService::orderVars($order));
        $this->assertStringContainsString('Hola Ana', $text);
        $this->assertStringContainsString('OT-00077', $text);
        $this->assertStringContainsString('Kamsys Network', $text);
    }

    public function test_office_opens_whatsapp_or_sends_by_api(): void
    {
        $office = $this->userWithRoles('secretaria');
        $order = WorkOrder::factory()->create(['client_name' => 'Ana Reyes', 'client_phone' => '809-555-0142']);
        $this->actingAs($office)->get(route('orders.show', $order))->assertOk()->assertSee('WhatsApp al cliente')->assertDontSee('Enviar por la API');

        $r = $this->actingAs($office)->post(route('orders.whatsapp', $order), ['template' => 'en_camino', 'mode' => 'link']);
        $r->assertRedirect();
        $this->assertStringStartsWith('https://wa.me/18095550142?text=Hola%20Ana', $r->headers->get('Location'));
        $this->assertDatabaseHas('message_logs', ['mode' => 'link', 'status' => 'opened', 'work_order_id' => $order->id]);
        $this->actingAs($office)->post(route('orders.whatsapp', $order), ['template' => 'general', 'mode' => 'api'])->assertSessionHasErrors('whatsapp');

        $this->configureApi();
        $this->actingAs($office)->get(route('orders.show', $order))->assertSee('Enviar por la API');
        $this->actingAs($office)->post(route('orders.whatsapp', $order), ['template' => 'general', 'body' => 'Su equipo está listo.', 'mode' => 'api'])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        Http::assertSent(fn (Request $q) => str_contains($q->url(), 'graph.facebook.com/v23.0/1234567890/messages')
            && $q['to'] === '18095550142' && $q['text']['body'] === 'Su equipo está listo.' && $q->hasHeader('Authorization', 'Bearer EAAtoken-de-prueba-de-whatsapp'));
        $this->assertSame('wamid.PRUEBA', MessageLog::where('mode', 'api')->value('provider_id'));

        // El técnico no envía desde el portal (usa los botones de su app)
        [$tech] = $this->technician();
        $this->actingAs($tech)->post(route('orders.whatsapp', $order), ['template' => 'general', 'mode' => 'link'])->assertForbidden();
        $noPhone = WorkOrder::factory()->create(['client_phone' => null]);
        $this->actingAs($office)->post(route('orders.whatsapp', $noPhone), ['template' => 'general', 'mode' => 'link'])->assertSessionHasErrors('whatsapp');
    }

    public function test_settings_templates_and_automatic_en_route_notice(): void
    {
        $admin = $this->userWithRoles('superusuario');
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('integrations.whatsapp'))->assertForbidden();
        $this->actingAs($admin)->get(route('integrations.whatsapp'))->assertOk()->assertSee('Técnico en camino');
        $this->actingAs($admin)->put(route('integrations.whatsapp.update'), ['enabled' => 1, 'graph_version' => 'v23.0'])->assertSessionHasErrors('phone_number_id');
        $this->actingAs($admin)->put(route('integrations.whatsapp.update'), ['enabled' => 1, 'phone_number_id' => '1234567890', 'graph_version' => 'v23.0',
            'access_token' => 'EAAtoken-de-prueba-de-whatsapp'])->assertSessionHasNoErrors();
        $this->assertSame('EAAtoken-de-prueba-de-whatsapp', IntegrationSetting::for('whatsapp')->secret);
        $this->assertDatabaseHas('audit_logs', ['action' => 'integrations.whatsapp_updated']);

        $tpl = MessageTemplate::where('key', 'en_camino')->first();
        $this->actingAs($admin)->put(route('integrations.whatsapp.templates'), ['templates' => [$tpl->id => [
            'body' => 'Hola {cliente}, {tecnico} va en camino ({orden}).', 'meta_template' => 'tecnico_en_camino', 'meta_language' => 'es', 'auto' => 1, 'active' => 1,
        ]]])->assertSessionHasNoErrors();

        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.AUTO']]])]);
        [$techUser, $tech] = $this->technician();
        $tech->forceFill(['first_name' => 'Luis'])->save();
        $order = WorkOrder::factory()->create(['assigned_employee_id' => $tech->id, 'status' => 'assigned', 'client_name' => 'Ana Reyes',
            'client_phone' => '8095550142', 'code' => 'OT-00090']);
        app(WorkOrderService::class)->advance($techUser, $order, 'en_route');
        Http::assertSent(fn (Request $q) => ($q['type'] ?? null) === 'template' && $q['template']['name'] === 'tecnico_en_camino'
            && $q['template']['components'][0]['parameters'][1]['text'] === 'Luis' && $q['template']['components'][0]['parameters'][2]['text'] === 'OT-00090');
        $this->assertDatabaseHas('message_logs', ['template_key' => 'en_camino', 'status' => 'sent', 'provider_id' => 'wamid.AUTO', 'work_order_id' => $order->id]);
    }

    private function technician(): array
    {
        $employee = Employee::factory()->create();
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $employee->id])->save();

        return [$user->fresh(), $employee];
    }
}
