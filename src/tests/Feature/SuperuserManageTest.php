<?php

namespace Tests\Feature;

use App\Domain\Chat\ChatService;
use App\Models\Chat\Conversation;
use App\Models\Employee;
use App\Models\FleetPhone;
use App\Models\User;
use App\Models\WorkOrder;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2.55 · Superusuarios en todo KN Chat, menú «Gestión» de la app según permisos y códigos de desbloqueo de las flotas. */
class SuperuserManageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
    }

    private function tech(string $name = 'Juan'): User
    {
        $e = Employee::factory()->create(['first_name' => $name, 'last_name' => 'Técnico', 'status' => 'active']);
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => $e->id, 'name' => $name.' Técnico'])->save();

        return $u->fresh();
    }

    private function app(User $u): array
    {
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $u->username, 'password' => self::PASSWORD, 'device_name' => 'A15', 'app_version' => '1.30.0'])
            ->assertCreated()->json('token');

        return ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
    }

    public function test_superusers_are_added_to_every_conversation_and_can_always_write(): void
    {
        $su = $this->userWithRoles('superusuario');
        $su->forceFill(['name' => 'Ivan Superusuario'])->save();
        $sec = $this->userWithRoles('secretaria');
        $juan = $this->tech('Juan');
        $pedro = $this->tech('Pedro');
        $chat = app(ChatService::class);

        // directa entre otros dos: el superusuario entra como «Administra» y el nombre sigue siendo el de la otra persona
        $d = $chat->direct($juan, $pedro);
        $this->assertSame('admin', $d->fresh()->participantFor($su)?->role);
        $this->assertSame('Pedro Técnico', $d->fresh()->load('participants.user')->displayName($juan));
        $this->assertSame('Juan Técnico ↔ Pedro Técnico', $d->fresh()->load('participants.user')->displayName($su));

        // conversación de la orden
        $order = WorkOrder::factory()->create(['status' => 'pending']);
        $this->actingAs($sec)->put(route('orders.assign', $order), ['assignee' => 'e:'.$juan->employee_id])->assertSessionHasNoErrors();
        $oc = Conversation::where('work_order_id', $order->id)->firstOrFail();
        $this->assertSame('admin', $oc->participantFor($su)?->role);

        // una conversación vieja sin él: entra al abrir su bandeja
        $old = Conversation::create(['type' => 'group', 'title' => 'Grupo viejo', 'created_by' => $sec->id]);
        $chat->join($old, $sec, 'admin', $sec, false);
        $this->actingAs($su)->getJson(route('chat.inbox'))->assertOk()->assertJsonFragment(['name' => 'Grupo viejo']);
        $this->assertSame('admin', $old->fresh()->participantFor($su)?->role);

        // escribe aunque la conversación esté cerrada o en el historial; un técnico no
        $old->forceFill(['closed_at' => now(), 'archived_at' => now()])->save();
        $this->actingAs($su)->postJson(route('chat.send', $old), ['body' => 'Revisado'])->assertCreated();
        $this->actingAs($juan)->postJson(route('chat.send', $old), ['body' => 'Hola'])->assertForbidden();
        $this->actingAs($su)->postJson(route('chat.send', $d), ['body' => 'Buenos días, equipo'])->assertCreated();
    }

    public function test_manage_menu_follows_each_users_permissions(): void
    {
        $su = $this->userWithRoles('superusuario');
        $menu = collect($this->getJson('/api/mobile/v1/me', $this->app($su))->assertOk()->assertJsonPath('admin', true)->json('manage'))->pluck('to')->all();
        $this->assertEqualsCanonicalizing(['orders.board', 'people.employees', 'attendance', 'leave', 'fleet', 'fleet.phones'], $menu);

        $sec = $this->userWithRoles('secretaria');
        $sec->forceFill(['employee_id' => Employee::factory()->create(['status' => 'active'])->id])->save();   // la app pide ficha enlazada
        $menu = collect($this->getJson('/api/mobile/v1/me', $this->app($sec))->json('manage'))->pluck('to')->all();
        $this->assertContains('orders.board', $menu);
        $this->assertNotContains('fleet.phones', $menu);

        $tech = $this->tech();
        $h = $this->app($tech);
        $this->getJson('/api/mobile/v1/me', $h)->assertJsonPath('manage', [])->assertJsonPath('admin', false);
        $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'people.employees'])->assertForbidden();
        $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'fleet.phones'])->assertForbidden();

        // el superusuario abre el tablero en vivo desde la app
        $url = $this->withHeaders($this->app($su))->postJson('/api/mobile/v1/web-session', ['to' => 'orders.board'])->assertOk()->json('url');
        auth()->logout();
        $this->get($url)->assertRedirect(route('orders.board'));
    }

    public function test_phones_report_their_mdm_secret_and_superusers_see_the_codes(): void
    {
        $tech = $this->tech();
        $tech->employee->forceFill(['fleet_label' => 'Flota 07'])->save();
        $secret = 'x7Kq9vR2mN4pL8sT1wY6zB3cD5fG0hJ';
        $this->postJson('/api/mobile/v1/fleet/mdm', ['short_id' => 'ab12cd', 'secret' => $secret, 'fleet_label' => 'Flota 07', 'model' => 'Samsung A15'], $this->app($tech))
            ->assertOk();
        $phone = FleetPhone::firstOrFail();
        $this->assertSame('AB12CD', $phone->short_id);
        $this->assertStringNotContainsString($secret, (string) \DB::table('fleet_phones')->value('emergency_secret'));   // cifrado

        // mismo cálculo que el teléfono (EmergencyCode.kt)
        $w = intdiv(time(), 3600);
        $kiosco = FleetPhone::code($secret, 'kiosco', $w);
        $this->assertMatchesRegularExpression('/^\d{8}$/', $kiosco);
        $this->assertSame('00014069', FleetPhone::code('s3cr3t-abc', 'kiosco', 493512));

        $su = $this->userWithRoles('superusuario');
        $this->actingAs($su)->get(route('fleet.phones'))->assertOk()->assertSee('Flota 07')->assertSee('AB12CD')
            ->assertSee($kiosco)->assertSee(FleetPhone::code($secret, 'liberar', $w))->assertSee('Juan Técnico');
        $this->assertDatabaseHas('audit_logs', ['action' => 'fleet.codes_viewed', 'actor_id' => $su->id]);
        $this->actingAs($this->userWithRoles('gerente'))->get(route('fleet.phones'))->assertForbidden();
    }

    public function test_board_shows_the_phone_and_a_live_route_link(): void
    {
        $su = $this->userWithRoles('superusuario');
        $juan = $this->tech();
        $juan->employee->forceFill(['fleet_label' => 'Flota 07'])->save();
        \App\Models\EmployeeLocation::create(['employee_id' => $juan->employee_id, 'latitude' => 18.45, 'longitude' => -69.66, 'accuracy' => 8, 'source' => 'periodic', 'recorded_at' => now()]);
        $order = WorkOrder::factory()->create(['status' => 'pending']);
        $this->actingAs($su)->put(route('orders.assign', $order), ['assignee' => 'e:'.$juan->employee_id])->assertSessionHasNoErrors();
        $this->actingAs($su)->getJson(route('orders.board.data'))->assertOk()->assertJsonFragment(['fleet' => 'Flota 07']);
        $this->actingAs($su)->get(route('people.employees.route', [$juan->employee_id, 'vivo' => 1]))->assertOk()->assertSee('En vivo');
    }

    public function test_map_tiles_are_served_and_cached_by_the_portal(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Http::fake(['server.arcgisonline.com/*' => \Illuminate\Support\Facades\Http::response("\xFF\xD8\xFFjpeg", 200)]);
        $this->get('/mapa/mosaico/calles/12/1180/1790')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/mapa/mosaico/calles/12/1180/1790')->assertOk();
        \Illuminate\Support\Facades\Http::assertSentCount(1);   // la segunda sale de la caché
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_ends_with($r->url(), 'World_Street_Map/MapServer/tile/12/1790/1180'));
        $this->get('/mapa/mosaico/calles/3/99/1')->assertNotFound();
        $this->get('/mapa/mosaico/otra/3/1/1')->assertNotFound();
    }
}
