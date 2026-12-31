<?php

namespace Tests\Feature;

use App\Domain\Chat\ChatService;
use App\Domain\Orders\WorkOrderService;
use App\Models\Chat\Conversation;
use App\Models\Chat\Message;
use App\Models\Chat\Participant;
use App\Models\Employee;
use App\Models\User;
use App\Models\WorkOrder;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.42 · KN Chat: conversaciones, permisos, conversación de la orden, mensajes inalterables y la API de la app. */
class KnChatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
        Storage::fake('local');
    }

    private function tech(string $name): User
    {
        $e = Employee::factory()->create(['first_name' => $name, 'last_name' => 'Técnico', 'status' => 'active']);
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => $e->id, 'name' => $name.' Técnico'])->save();

        return $u->fresh();
    }

    private function named(string $role, string $name): User
    {
        $u = $this->userWithRoles($role);
        $u->forceFill(['name' => $name])->save();

        return $u->fresh();
    }

    private function msgs(Conversation $c): array
    {
        return $c->messages()->orderBy('id')->pluck('body')->all();
    }

    public function test_order_conversation_opens_by_itself_and_follows_the_order(): void
    {
        $sec = $this->named('secretaria', 'Ana Secretaria');
        $sup = $this->named('encargado', 'Luis Supervisor');
        $juan = $this->tech('Juan');
        $pedro = $this->tech('Pedro');
        $order = WorkOrder::factory()->create(['status' => 'pending', 'client_name' => 'Cliente Prueba']);

        $this->actingAs($sec)->put(route('orders.assign', $order), ['assignee' => 'e:'.$juan->employee_id])->assertSessionHasNoErrors();
        $c = Conversation::where('work_order_id', $order->id)->first();
        $this->assertNotNull($c);
        $this->assertSame('order', $c->type);
        $active = $c->active()->pluck('role', 'user_id');
        $this->assertSame('member', $active[$sec->id] ?? null);
        $this->assertSame('member', $active[$sup->id] ?? null);
        $this->assertSame('member', $active[$juan->id] ?? null);
        $this->assertTrue(collect($this->msgs($c))->contains(fn ($b) => str_contains((string) $b, 'Asignada')));

        // el técnico avanza: aparece en la conversación
        app(WorkOrderService::class)->advance($juan, $order->fresh(), 'en_route');
        $this->assertTrue(collect($this->msgs($c))->contains(fn ($b) => str_starts_with((string) $b, '🚗 En camino')));

        // se reasigna: entra el nuevo y el anterior queda como lector
        $this->actingAs($sec)->put(route('orders.assign', $order->fresh()), ['assignee' => 'e:'.$pedro->employee_id])->assertSessionHasNoErrors();
        $active = $c->fresh()->active()->pluck('role', 'user_id');
        $this->assertSame('member', $active[$pedro->id] ?? null);
        $this->assertSame('reader', $active[$juan->id] ?? null);
        $this->actingAs($juan)->postJson(route('chat.send', $c), ['body' => 'Hola'])->assertForbidden();
        $this->actingAs($juan)->getJson(route('chat.messages', $c))->assertOk()->assertJsonPath('conversation.can_write', false);
        $this->actingAs($pedro)->postJson(route('chat.send', $c), ['body' => 'Voy para allá'])->assertCreated();

        // desde la orden se abre su conversación
        $this->actingAs($sec)->get(route('orders.show', $order))->assertSee('Conversación de la orden');
        $this->actingAs($sec)->get(route('chat.order', $order))->assertRedirect(route('chat.index', ['c' => $c->id]));
        $this->actingAs($pedro)->get(route('chat.index', ['c' => $c->id]))->assertOk()->assertSee('KN Chat');
    }

    public function test_messages_files_mentions_receipts_and_retraction(): void
    {
        $a = $this->named('secretaria', 'Ana Secretaria');
        $b = $this->tech('Juan');
        $boss = $this->named('gerente', 'Gerente General');
        $c = app(ChatService::class)->direct($a, $b);
        $this->assertSame($c->id, app(ChatService::class)->direct($b, $a)->id, 'la directa no se repite');

        $this->actingAs($a)->postJson(route('chat.send', $c), ['body' => 'Hola @Juan, ¿cómo va?', 'client_uuid' => 'u-1'])->assertCreated();
        $this->actingAs($a)->postJson(route('chat.send', $c), ['body' => 'Hola @Juan, ¿cómo va?', 'client_uuid' => 'u-1'])->assertCreated();   // reintento: no se duplica
        $this->assertSame(1, $c->messages()->where('sender_kind', 'user')->count());
        $this->assertSame([$b->id], Message::where('client_uuid', 'u-1')->first()->mentions);

        $this->actingAs($b)->getJson(route('chat.inbox'))->assertOk()->assertJsonPath('unread', 1)->assertJsonPath('data.0.unread', 1);
        $this->actingAs($b)->getJson(route('chat.messages', $c))->assertOk()->assertJsonPath('messages.0.body', 'Hola @Juan, ¿cómo va?');
        $this->actingAs($b)->getJson(route('chat.inbox'))->assertJsonPath('unread', 0);
        $first = Message::where('client_uuid', 'u-1')->value('id');
        $this->actingAs($a)->getJson(route('chat.messages', $c))->assertJsonPath('receipts.read', $first);

        // foto, nota de voz, ubicación y respuesta
        $photo = UploadedFile::fake()->image('poste.jpg', 300, 200);
        $r = $this->actingAs($b)->post(route('chat.send', $c), ['file' => $photo, 'body' => 'Así está el poste', 'reply_to' => $first], ['Accept' => 'application/json'])->assertCreated();
        $this->assertSame('image', $r->json('message.kind'));
        $this->assertSame($first, $r->json('message.reply_to.id'));
        $this->actingAs($b)->post(route('chat.send', $c), ['file' => UploadedFile::fake()->create('nota-de-voz.webm', 30, 'audio/webm'), 'voice' => 1], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('message.kind', 'audio');
        $this->actingAs($b)->postJson(route('chat.send', $c), ['latitude' => 18.45, 'longitude' => -69.62])->assertCreated()->assertJsonPath('message.kind', 'location');
        $this->actingAs($b)->postJson(route('chat.send', $c), ['body' => '   '])->assertStatus(422);
        $img = Message::where('kind', 'image')->first();
        $this->actingAs($a)->get(route('chat.file', $img))->assertOk();

        // retirar: los demás ya no lo ven; quien ve todo sí; nunca se edita ni se borra
        $this->actingAs($a)->postJson(route('chat.retract', $img))->assertForbidden();
        $this->actingAs($b)->postJson(route('chat.retract', $img))->assertOk();
        $this->actingAs($a)->getJson(route('chat.messages', $c))->assertOk()->assertJsonFragment(['retracted' => true, 'body' => null]);
        $this->actingAs($a)->get(route('chat.file', $img))->assertNotFound();
        $this->actingAs($boss)->getJson(route('chat.messages', $c))->assertOk()->assertJsonFragment(['body' => 'Así está el poste', 'retracted' => true]);
        $this->expectException(\LogicException::class);
        $img->fresh()->update(['body' => 'cambiado']);
    }

    public function test_groups_participants_and_central_control(): void
    {
        $sup = $this->named('encargado', 'Luis Supervisor');
        $sec = $this->named('secretaria', 'Ana Secretaria');
        $juan = $this->tech('Juan');
        $pedro = $this->tech('Pedro');
        $boss = $this->named('gerente', 'Gerente General');
        $other = $this->named('asistente', 'Otra Persona');

        // solo el supervisor (o superusuario) crea grupos
        $this->actingAs($sec)->postJson(route('chat.group'), ['title' => 'Oficina', 'users' => [$juan->id]])->assertForbidden();
        $id = $this->actingAs($sup)->postJson(route('chat.group'), ['title' => 'Técnicos Boca Chica', 'users' => [$juan->id, $sec->id]])->assertOk()->json('id');
        $g = Conversation::find($id);
        $this->assertSame(3, $g->active()->count());

        $this->actingAs($sec)->postJson(route('chat.participants.add', $g), ['user_id' => $pedro->id])->assertForbidden();
        $this->actingAs($sup)->postJson(route('chat.participants.add', $g), ['user_id' => $pedro->id])->assertOk();
        $this->actingAs($sup)->putJson(route('chat.participants.role', [$g, $juan]), ['role' => 'reader'])->assertOk();
        $this->actingAs($juan)->postJson(route('chat.send', $g), ['body' => 'hola'])->assertForbidden();
        $this->actingAs($sup)->deleteJson(route('chat.participants.remove', [$g, $pedro]))->assertOk();
        $this->actingAs($pedro)->getJson(route('chat.messages', $g))->assertForbidden();
        $bodies = $this->msgs($g);
        $this->assertTrue(collect($bodies)->contains(fn ($b) => str_contains((string) $b, 'agregó a Pedro Técnico')));
        $this->assertTrue(collect($bodies)->contains(fn ($b) => str_contains((string) $b, 'sacó a Pedro Técnico')));

        // nadie fuera ve el grupo; el gerente (control central) ve todas
        $this->actingAs($other)->getJson(route('chat.messages', $g))->assertForbidden();
        $this->actingAs($boss)->getJson(route('chat.inbox'))->assertJsonCount(0, 'data');
        $this->actingAs($boss)->getJson(route('chat.inbox', ['all' => 1]))->assertJsonFragment(['name' => 'Técnicos Boca Chica']);
        $this->actingAs($boss)->getJson(route('chat.messages', $g))->assertOk()->assertJsonPath('conversation.member', false);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chat.group_created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'chat.participant_removed']);

        // el menú muestra KN Chat a quien lo usa
        $this->actingAs($sec)->get(route('chat.index'))->assertOk()->assertSee('KN Chat');
        $this->assertSame([], Participant::where('user_id', $other->id)->pluck('id')->all());
    }

    public function test_mobile_app_uses_the_same_chat(): void
    {
        $sec = $this->named('secretaria', 'Ana Secretaria');
        $juan = $this->tech('Juan');
        $order = WorkOrder::factory()->create(['status' => 'pending']);
        $this->actingAs($sec)->put(route('orders.assign', $order), ['assignee' => 'e:'.$juan->employee_id])->assertSessionHasNoErrors();
        auth()->logout();

        $token = $this->postJson('/api/mobile/v1/login', ['username' => $juan->username, 'password' => self::PASSWORD, 'device_name' => 'Samsung A15', 'app_version' => '1.23.0'])
            ->assertCreated()->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->getJson('/api/mobile/v1/me', $h)->assertOk()->assertJsonPath('chat', true);
        $cid = $this->getJson('/api/mobile/v1/chat/order/'.$order->id, $h)->assertOk()->json('id');
        $this->getJson('/api/mobile/v1/chat', $h)->assertOk()->assertJsonFragment(['id' => $cid]);
        $this->postJson('/api/mobile/v1/chat/'.$cid.'/messages', ['body' => 'Llegando al cliente', 'client_uuid' => 'app-1'], $h)->assertCreated()
            ->assertJsonPath('message.channel', 'app')->assertJsonPath('message.mine', true);
        $this->getJson('/api/mobile/v1/chat/'.$cid.'/messages', $h)->assertOk()->assertJsonPath('conversation.can_write', true);
        $this->postJson('/api/mobile/v1/chat/delivered', ['up_to' => 999999], $h)->assertOk();
        $this->getJson('/api/mobile/v1/chat/users', $h)->assertOk()->assertJsonFragment(['name' => 'Ana Secretaria']);
        $other = WorkOrder::factory()->create(['status' => 'pending']);
        $this->getJson('/api/mobile/v1/chat/order/'.$other->id, $h)->assertNotFound();
    }

    /** 2.53 · Orden cerrada por la oficina o cancelada → su conversación pasa al historial (solo lectura); si se reactiva, vuelve. */
    public function test_order_conversations_are_archived_when_the_order_is_closed_or_cancelled(): void
    {
        $sec = $this->named('secretaria', 'Ana Secretaria');
        $juan = $this->tech('Juan');
        $order = WorkOrder::factory()->create(['status' => 'pending', 'client_name' => 'Cliente Prueba']);
        $other = WorkOrder::factory()->create(['status' => 'pending', 'client_name' => 'Cliente Activo']);
        $this->actingAs($sec)->put(route('orders.assign', $order), ['assignee' => 'e:'.$juan->employee_id])->assertSessionHasNoErrors();
        $this->actingAs($sec)->put(route('orders.assign', $other), ['assignee' => 'e:'.$juan->employee_id])->assertSessionHasNoErrors();
        $c = Conversation::where('work_order_id', $order->id)->firstOrFail();
        $c2 = Conversation::where('work_order_id', $other->id)->firstOrFail();
        $this->actingAs($juan)->postJson(route('chat.send', $c), ['body' => 'Mensaje antes de cancelar'])->assertCreated();

        // cancelada → historial
        $order->forceFill(['status' => 'cancelled'])->save();
        \App\Models\WorkOrderEvent::create(['work_order_id' => $order->id, 'user_id' => $sec->id, 'type' => 'status_changed', 'from_status' => 'assigned', 'to_status' => 'cancelled', 'comment' => 'Cliente desistió']);
        $c->refresh();
        $this->assertNotNull($c->archived_at);
        $this->assertTrue(collect($this->msgs($c))->contains(fn ($b) => str_starts_with((string) $b, '🗄 Conversación archivada')));

        $ids = fn ($j) => collect($j['data'])->pluck('id')->all();
        $active = $this->actingAs($sec)->getJson(route('chat.inbox'))->assertOk()->json();
        $this->assertNotContains($c->id, $ids($active));
        $this->assertContains($c2->id, $ids($active));
        $this->assertSame(0, $active['unread'] - collect($active['data'])->sum('unread'));   // los no leídos del historial no cuentan
        $hist = $this->actingAs($sec)->getJson(route('chat.inbox', ['historial' => 1]))->assertOk()->json();
        $this->assertSame([$c->id], $ids($hist));
        $this->assertTrue($hist['data'][0]['archived']);
        // solo lectura
        $this->actingAs($sec)->getJson(route('chat.messages', $c))->assertOk()->assertJsonPath('conversation.can_write', false)->assertJsonPath('conversation.archived', true);
        $this->actingAs($sec)->postJson(route('chat.send', $c), ['body' => 'Hola'])->assertForbidden();
        // la app también
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $juan->username, 'password' => self::PASSWORD, 'device_name' => 'Flota 2'])->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->assertNotContains($c->id, collect($this->withHeaders($h)->getJson('/api/mobile/v1/chat')->assertOk()->json('data'))->pluck('id')->all());
        $this->assertContains($c->id, collect($this->withHeaders($h)->getJson('/api/mobile/v1/chat?historial=1')->assertOk()->json('data'))->pluck('id')->all());
        $this->flushHeaders();

        // se reactiva → vuelve a las activas
        $order->forceFill(['status' => 'assigned'])->save();
        \App\Models\WorkOrderEvent::create(['work_order_id' => $order->id, 'user_id' => $sec->id, 'type' => 'status_changed', 'from_status' => 'cancelled', 'to_status' => 'assigned']);
        $this->assertNull($c->fresh()->archived_at);

        // cerrada por la oficina → historial
        $other->forceFill(['status' => 'completed', 'closed_at' => now(), 'closed_by' => $sec->id])->save();
        \App\Models\WorkOrderEvent::create(['work_order_id' => $other->id, 'user_id' => $sec->id, 'type' => 'closed', 'comment' => 'Orden cerrada por la oficina']);
        $this->assertNotNull($c2->fresh()->archived_at);
    }
}

