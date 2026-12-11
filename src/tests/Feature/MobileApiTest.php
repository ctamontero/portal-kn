<?php

namespace Tests\Feature;

use App\Models\AccessLog;
use App\Models\DeviceToken;
use App\Models\Employee;
use App\Models\EmployeeLocation;
use App\Models\User;
use App\Models\WorkOrder;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\DomispFake;
use Tests\TestCase;

class MobileApiTest extends TestCase
{
    use DomispFake, RefreshDatabase;

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function technician(): array
    {
        $employee = Employee::factory()->create();
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $employee->id])->save();

        return [$user->fresh(), $employee];
    }

    private function login(User $user): string
    {
        return $this->postJson('/api/mobile/v1/login', ['username' => $user->username, 'password' => self::PASSWORD, 'device_name' => 'Samsung A15', 'app_version' => '1.0.0'])
            ->assertCreated()->json('token');
    }

    private function api(string $token): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    public function test_login_issues_a_hashed_token_and_rules_apply(): void
    {
        [$tech] = $this->technician();
        $response = $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'Samsung A15'])
            ->assertCreated()->assertJsonPath('user.username', $tech->username)->assertJsonPath('config.step_reminder_minutes', 5);
        $token = $response->json('token');
        $this->assertStringStartsWith('kn_', $token);
        $this->assertDatabaseMissing('device_tokens', ['token_hash' => $token]);
        $this->assertDatabaseHas('device_tokens', ['token_hash' => hash('sha256', $token), 'name' => 'Samsung A15']);
        $this->assertDatabaseHas('access_logs', ['user_id' => $tech->id, 'event' => AccessLog::LOGIN]);

        $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => 'mala', 'device_name' => 'x'])->assertStatus(422);
        $office = $this->userWithRoles('secretaria');
        $this->postJson('/api/mobile/v1/login', ['username' => $office->username, 'password' => self::PASSWORD, 'device_name' => 'x'])->assertForbidden();
        $temp = $this->technician()[0];
        $temp->forceFill(['must_change_password' => true])->save();
        $this->postJson('/api/mobile/v1/login', ['username' => $temp->username, 'password' => self::PASSWORD, 'device_name' => 'x'])->assertForbidden();
        $this->post('/api/mobile/v1/login', ['username' => $tech->username])->assertStatus(422)->assertJsonValidationErrors('password');
    }

    public function test_temporary_password_is_changed_from_the_app(): void
    {
        [$temp] = $this->technician();
        $temp->forceFill(['must_change_password' => true])->save();
        $login = ['username' => $temp->username, 'password' => self::PASSWORD, 'device_name' => 'A15'];
        // la app vieja sigue mandando al portal web
        $this->postJson('/api/mobile/v1/login', $login + ['app_version' => '1.6.0'])->assertForbidden();
        // desde la 1.7.0 entra, pero solo puede cambiar la contraseña
        $token = $this->postJson('/api/mobile/v1/login', $login + ['app_version' => '1.7.0'])->assertCreated()
            ->assertJsonPath('must_change_password', true)->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->withHeaders($h)->getJson('/api/mobile/v1/orders')->assertForbidden()->assertJsonPath('code', 'password_change_required');
        $this->withHeaders($h)->getJson('/api/mobile/v1/payslips')->assertForbidden();
        $this->withHeaders($h)->getJson('/api/mobile/v1/me')->assertOk()->assertJsonPath('must_change_password', true);
        $this->withHeaders($h)->postJson('/api/mobile/v1/password', ['current_password' => self::PASSWORD, 'password' => 'Nueva-Clave-2026',
            'password_confirmation' => 'Nueva-Clave-2026'])->assertOk();
        $this->assertFalse((bool) $temp->fresh()->must_change_password);
        $this->withHeaders($h)->getJson('/api/mobile/v1/orders')->assertOk();
        $this->withHeaders($h)->getJson('/api/mobile/v1/me')->assertJsonPath('must_change_password', false);
    }

    public function test_token_is_required_and_revocation_or_deactivation_cut_access(): void
    {
        [$tech] = $this->technician();
        $this->getJson('/api/mobile/v1/me')->assertUnauthorized();
        $this->api('kn_falso')->getJson('/api/mobile/v1/me')->assertUnauthorized();

        $token = $this->login($tech);
        $this->api($token)->getJson('/api/mobile/v1/me')->assertOk()->assertJsonPath('employee.id', $tech->employee_id);

        $ceo = $this->userWithRoles('superusuario');
        $device = DeviceToken::firstOrFail();
        $this->actingAs($ceo)->put(route('admin.devices.revoke', $device), ['reason' => 'Teléfono perdido'])->assertSessionHasNoErrors();
        $this->api($token)->getJson('/api/mobile/v1/me')->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['action' => 'devices.revoked', 'reason' => 'Teléfono perdido']);

        $token2 = $this->login($tech);
        app(\App\Domain\Identity\AccessControlService::class)->setActive($ceo, $tech, false, 'Fin de contrato');
        $this->api($token2)->getJson('/api/mobile/v1/me')->assertUnauthorized();
        $this->assertSame(0, DeviceToken::whereNull('revoked_at')->count());

        $this->actingAs($ceo)->get(route('admin.devices.index', ['estado' => 'todos']))->assertOk()->assertSee('Samsung A15');
    }

    public function test_orders_follow_the_same_field_rules(): void
    {
        Storage::fake('local');
        $this->configureDomisp();
        $this->fakeDomisp();
        [$tech, $employee] = $this->technician();
        [, $other] = $this->technician();
        $mine = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $employee->id, 'address' => 'Calle Duarte 10', 'client_phone' => '809-555-0142']);
        $notMine = WorkOrder::factory()->create(['status' => 'assigned', 'assigned_employee_id' => $other->id]);
        $token = $this->login($tech);

        $this->api($token)->getJson('/api/mobile/v1/orders')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', $mine->code)->assertJsonPath('data.0.step', 'en_route')->assertJsonPath('data.0.location', null);
        $this->api($token)->getJson("/api/mobile/v1/orders/{$notMine->id}")->assertNotFound();
        $this->api($token)->getJson("/api/mobile/v1/orders/{$mine->id}/service")->assertStatus(409);

        $this->api($token)->postJson("/api/mobile/v1/orders/{$mine->id}/steps", ['action' => 'in_progress'])->assertStatus(409);
        $this->api($token)->postJson("/api/mobile/v1/orders/{$mine->id}/steps", ['action' => 'en_route', 'gps_lat' => 18.45, 'gps_lng' => -69.61, 'gps_acc' => 9])
            ->assertOk()->assertJsonPath('data.step', 'in_progress')->assertJsonPath('data.location.address', 'Calle Duarte 10');
        $this->assertDatabaseHas('employee_locations', ['work_order_id' => $mine->id, 'step' => 'en_route']);
        $this->api($token)->getJson("/api/mobile/v1/orders/{$mine->id}/service")->assertOk()->assertJsonPath('data.plan', '50 Mbps');

        $this->api($token)->postJson("/api/mobile/v1/orders/{$mine->id}/steps", ['action' => 'in_progress'])->assertOk();
        $this->api($token)->postJson("/api/mobile/v1/orders/{$mine->id}/steps", ['action' => 'evidence_done'])->assertStatus(409);
        $this->api($token)->post("/api/mobile/v1/orders/{$mine->id}/evidence", ['files' => [UploadedFile::fake()->createWithContent('a.jpg', base64_decode(self::JPEG))]])
            ->assertCreated()->assertJsonPath('saved', 1);
        // 2.32 · firma del cliente desde la app
        $this->api($token)->postJson("/api/mobile/v1/orders/{$mine->id}/steps", ['action' => 'evidence_done'])->assertStatus(409);
        $this->api($token)->post("/api/mobile/v1/orders/{$mine->id}/signature", ['signer_name' => 'Juan Gómez',
            'signature' => UploadedFile::fake()->createWithContent('firma.jpg', base64_decode(self::JPEG))])
            ->assertOk()->assertJsonPath('data.signature', 'signed')->assertJsonPath('data.signer_name', 'Juan Gómez');
        $this->api($token)->postJson("/api/mobile/v1/orders/{$mine->id}/steps", ['action' => 'evidence_done'])->assertOk();
        $this->api($token)->postJson("/api/mobile/v1/orders/{$mine->id}/steps", ['action' => 'resolution'])->assertStatus(422);
        $this->api($token)->postJson("/api/mobile/v1/orders/{$mine->id}/steps", ['action' => 'resolution', 'resolution' => 'Se cambió el conector.'])->assertOk();
        $this->api($token)->postJson("/api/mobile/v1/orders/{$mine->id}/steps", ['action' => 'complete'])->assertOk()->assertJsonPath('data.status', 'completed');

        // 2.8 · Completada: bloqueada (sin dirección ni evidencias), visible solo hasta la medianoche
        $detail = $this->api($token)->getJson("/api/mobile/v1/orders/{$mine->id}")->assertOk()
            ->assertJsonPath('data.locked', true)->assertJsonPath('data.location', null)->assertJsonPath('data.evidence', []);
        $this->assertStringNotContainsString('gps', json_encode($detail->json('data.history')), 'El técnico no recibe las ubicaciones.');
        $evidenceId = $mine->evidence()->value('id');
        $this->api($token)->get("/api/mobile/v1/orders/{$mine->id}/evidence/{$evidenceId}")->assertNotFound();
    }

    public function test_location_batch_respects_schedule_and_dedupes(): void
    {
        [$tech, $employee] = $this->technician();
        $token = $this->login($tech);
        $tz = config('portalkn.timezone');
        Carbon::setTestNow(Carbon::parse('2026-11-23 12:00', $tz)); // lunes

        $point = fn (string $at) => ['lat' => 18.45, 'lng' => -69.61, 'acc' => 10, 'recorded_at' => Carbon::parse($at, $tz)->toIso8601String()];
        $this->api($token)->postJson('/api/mobile/v1/locations', ['points' => [
            $point('2026-11-23 09:00'), $point('2026-11-23 09:02'), $point('2026-11-23 09:05'), // 09:02 repite
            $point('2026-11-22 10:00'),                                                    // domingo
            $point('2026-11-23 07:55'),                                                    // antes de las 8
            $point('2026-11-20 10:00'),                                                    // más de 48 h
            $point('2026-11-23 13:00'),                                                    // en el futuro
        ]])->assertOk()->assertJson(['received' => 7, 'saved' => 2]);

        $this->assertSame(2, EmployeeLocation::where('employee_id', $employee->id)->count());
        $this->api($token)->postJson('/api/mobile/v1/locations', ['points' => [$point('2026-11-23 09:05')]])->assertJson(['saved' => 0]); // reenvío
    }

    public function test_assignment_sends_push_when_firebase_is_configured(): void
    {
        [$tech, $employee] = $this->technician();
        $token = $this->login($tech);
        $this->api($token)->putJson('/api/mobile/v1/push-token', ['fcm_token' => 'fcm-token-de-prueba'])->assertOk();

        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $path = storage_path('framework/testing-firebase.json');
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, json_encode(['project_id' => 'kamsys-prueba', 'client_email' => 'push@kamsys-prueba.iam.gserviceaccount.com', 'private_key' => $pem]));
        config(['portalkn.push.credentials' => $path]);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.prueba', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'projects/kamsys-prueba/messages/1']),
        ]);

        $order = WorkOrder::factory()->create();
        $this->actingAs($this->userWithRoles('secretaria'))->put(route('orders.assign', $order), ['employee_id' => $employee->id])->assertSessionHasNoErrors();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'fcm.googleapis.com/v1/projects/kamsys-prueba/messages:send')
            && $r['message']['token'] === 'fcm-token-de-prueba' && $r['message']['data']['order_id'] === (string) $order->id
            && $r->hasHeader('Authorization', 'Bearer ya29.prueba'));
        @unlink($path);
    }

    public function test_assignment_works_without_firebase(): void
    {
        Http::fake();
        [, $employee] = $this->technician();
        $order = WorkOrder::factory()->create();
        $this->actingAs($this->userWithRoles('secretaria'))->put(route('orders.assign', $order), ['employee_id' => $employee->id])->assertSessionHasNoErrors();
        $this->assertSame('assigned', $order->fresh()->status);
        Http::assertNothingSent();
    }
}
