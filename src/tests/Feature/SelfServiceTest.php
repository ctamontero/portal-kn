<?php

namespace Tests\Feature;

use App\Integration\Sicf\RequestSigner;
use App\Models\DeviceToken;
use App\Models\Employee;
use App\Models\IncidentEvent;
use App\Models\IncidentFile;
use App\Models\IncidentReport;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\TestCase;

/** 2.6 · Mi cuenta: volantes, permisos y vacaciones, reportes de incidentes (web, app y API del SICF). */
class SelfServiceTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function staff(string $role, array $employee = []): User
    {
        $e = Employee::factory()->create($employee);
        $user = $this->userWithRoles($role);
        $user->forceFill(['employee_id' => $e->id])->save();

        return $user->fresh();
    }

    private function token(User $user): string
    {
        return $this->postJson('/api/mobile/v1/login', ['username' => $user->username, 'password' => self::PASSWORD, 'device_name' => 'Samsung A15'])
            ->assertCreated()->json('token');
    }

    private function api(string $token): static
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    /* ------------------------------ permisos y vacaciones ------------------------------ */

    public function test_vacation_balance_follows_years_of_service(): void
    {
        Carbon::setTestNow('2026-11-23 10:00:00');
        $service = app(\App\Domain\SelfService\LeaveService::class);

        $new = Employee::factory()->create(['hire_date' => '2026-03-01']);
        $this->assertFalse($service->balance($new)['eligible']);

        $two = Employee::factory()->create(['hire_date' => '2024-05-10']);
        $b = $service->balance($two);
        $this->assertTrue($b['eligible']);
        $this->assertSame(14, $b['entitled']);
        $this->assertSame('2026-05-10', $b['period_start']);

        $six = Employee::factory()->create(['hire_date' => '2020-01-15']);
        $this->assertSame(18, $service->balance($six)['entitled']);
    }

    public function test_technician_requests_vacation_and_manager_approves(): void
    {
        Carbon::setTestNow('2026-11-23 10:00:00'); // lunes
        $tech = $this->staff('tecnico', ['hire_date' => '2024-05-10']);
        $manager = $this->staff('gerente');

        // vacaciones: solo la fecha inicial; un domingo no es laborable
        $this->actingAs($tech)->post(route('account.leave.store'), [
            'type' => 'vacaciones', 'start_date' => '2026-12-06', 'reason' => 'Viaje familiar',
        ])->assertSessionHasErrors('start_date');
        // 2 años en la empresa: 14 días laborables (lun–sáb) desde el lunes 7 → martes 22 de diciembre
        $this->actingAs($tech)->post(route('account.leave.store'), [
            'type' => 'vacaciones', 'start_date' => '2026-12-07', 'end_date' => '2026-12-08', 'reason' => 'Viaje familiar',
        ])->assertSessionHasNoErrors();
        $leave = LeaveRequest::firstOrFail();
        $this->assertSame(14, $leave->days);
        $this->assertSame('2026-12-22', $leave->end_date->toDateString());
        $this->assertSame('pending', $leave->status);

        // no se solapan; y ya no quedan días para otra solicitud de vacaciones
        $this->actingAs($tech)->post(route('account.leave.store'), [
            'type' => 'permiso_personal', 'start_date' => '2026-12-09', 'reason' => 'Diligencia',
        ])->assertSessionHasErrors('start_date');
        $this->actingAs($tech)->post(route('account.leave.store'), [
            'type' => 'vacaciones', 'start_date' => '2027-01-11', 'reason' => 'Otra vez',
        ])->assertSessionHasErrors('start_date');

        // el técnico no aprueba ni cambia fechas; el encargado aprueba pero no cambia fechas
        $this->actingAs($tech)->put(route('people.leave.decide', $leave), ['decision' => 'approve'])->assertForbidden();
        $this->actingAs($this->staff('encargado'))->put(route('people.leave.reschedule', $leave), ['start_date' => '2026-12-14'])->assertForbidden();

        // la gerencia mueve el inicio al 14; con el feriado del 25 los 14 días terminan el 30
        \App\Models\Holiday::firstOrCreate(['date' => '2026-12-25'], ['name' => 'Navidad']);   // 2.15: ya viene cargado
        $this->actingAs($manager)->put(route('people.leave.reschedule', $leave), ['start_date' => '2026-12-14', 'note' => 'Por carga de trabajo'])
            ->assertSessionHasNoErrors();
        $leave->refresh();
        $this->assertSame('2026-12-14', $leave->start_date->toDateString());
        $this->assertSame('2026-12-30', $leave->end_date->toDateString());
        $this->assertSame(14, $leave->days);
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave.rescheduled', 'entity_id' => (string) $leave->id]);

        // rechazar exige motivo; aprobar
        $this->actingAs($manager)->put(route('people.leave.decide', $leave), ['decision' => 'reject'])->assertSessionHasErrors('leave');
        $this->actingAs($manager)->get(route('people.leave.index'))->assertOk()->assertSee($tech->employee->fullName())->assertSee('Cambiar fechas');
        $this->actingAs($manager)->put(route('people.leave.decide', $leave), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $leave->refresh();
        $this->assertSame('approved', $leave->status);
        $this->assertSame($manager->id, $leave->decided_by);
        $this->assertDatabaseHas('audit_logs', ['action' => 'leave.approved', 'entity_id' => (string) $leave->id]);

        // ya decidida: no se vuelve a decidir ni se cancela
        $this->actingAs($manager)->put(route('people.leave.decide', $leave), ['decision' => 'reject', 'note' => 'cambio de idea'])->assertSessionHasErrors('leave');
        $this->actingAs($tech)->put(route('account.leave.cancel', $leave))->assertSessionHasErrors('leave');

        $this->assertSame(14, app(\App\Domain\SelfService\LeaveService::class)->balance($tech->employee)['used']);
        $this->actingAs($tech)->get(route('account.leave'))->assertOk()->assertSee('Aprobada');
    }

    public function test_nobody_decides_their_own_request(): void
    {
        Carbon::setTestNow('2026-11-23 10:00:00');
        $manager = $this->staff('gerente');
        $this->actingAs($manager)->post(route('account.leave.store'), [
            'type' => 'permiso_personal', 'start_date' => '2026-11-27', 'reason' => 'Cita médica',
        ])->assertSessionHasNoErrors();
        $leave = LeaveRequest::firstOrFail();
        $this->actingAs($manager)->put(route('people.leave.decide', $leave), ['decision' => 'approve'])->assertSessionHasErrors('leave');
        $this->assertSame('pending', $leave->fresh()->status);
    }

    public function test_encargado_approves_but_secretaria_does_not(): void
    {
        $this->assertTrue($this->userWithRoles('encargado')->hasPermission('leave.approve'));
        $this->assertFalse($this->userWithRoles('secretaria')->hasPermission('leave.approve'));
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('people.leave.index'))->assertForbidden();
    }

    /* ------------------------------ incidentes ------------------------------ */

    public function test_report_with_photo_video_and_document_and_visibility_by_type(): void
    {
        $tech = $this->staff('tecnico');
        $secretary = $this->userWithRoles('secretaria');
        $manager = $this->userWithRoles('gerente');

        $this->actingAs($tech)->post(route('incidents.store'), [
            'type' => 'averia', 'title' => 'Escalera rota', 'description' => 'Se partió un peldaño en el vehículo 2',
            'gps_lat' => '18.4500000', 'gps_lng' => '-69.6400000', 'gps_acc' => '12',
            'files' => [
                UploadedFile::fake()->createWithContent('escalera.jpg', base64_decode(self::JPEG)),
                UploadedFile::fake()->create('video.mp4', 2048, 'video/mp4'),
                UploadedFile::fake()->create('acta.pdf', 100, 'application/pdf'),
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $averia = IncidentReport::where('type', 'averia')->firstOrFail();
        $this->assertSame(['document', 'photo', 'video'], $averia->files()->orderBy('kind')->pluck('kind')->all());
        $this->assertEquals(18.45, $averia->latitude);
        foreach ($averia->files as $f) {
            Storage::disk('local')->assertExists($f->path);
            $this->assertSame(64, strlen($f->sha256));
        }

        $this->actingAs($tech)->post(route('incidents.store'), [
            'type' => 'personal', 'title' => 'Asunto familiar', 'description' => 'Necesito hablar con gerencia',
        ])->assertSessionHasNoErrors();
        $personal = IncidentReport::where('type', 'personal')->firstOrFail();

        // la secretaría ve la avería pero no lo personal
        $this->actingAs($secretary)->get(route('incidents.index'))->assertOk()->assertSee('Escalera rota')->assertDontSee('Asunto familiar');
        $this->actingAs($secretary)->get(route('incidents.show', $personal))->assertNotFound();
        $this->actingAs($secretary)->get(route('incidents.file', [$averia, $averia->files->first()]))->assertOk();

        // la gerencia ve todo; el técnico solo lo suyo y no la lista de la oficina
        $this->actingAs($manager)->get(route('incidents.index'))->assertOk()->assertSee('Escalera rota')->assertSee('Asunto familiar');
        $this->actingAs($tech)->get(route('incidents.index'))->assertForbidden();
        $this->actingAs($tech)->get(route('incidents.mine'))->assertOk()->assertSee('Asunto familiar');
        $this->actingAs($this->staff('tecnico'))->get(route('incidents.show', $averia))->assertNotFound();

        // atender: cerrar exige nota; el técnico no cambia estados
        $this->actingAs($tech)->put(route('incidents.status', $averia), ['status' => 'closed', 'note' => 'listo'])->assertForbidden();
        $this->actingAs($secretary)->put(route('incidents.status', $averia), ['status' => 'closed'])->assertSessionHasErrors('status');
        $this->actingAs($secretary)->put(route('incidents.status', $averia), ['status' => 'closed', 'note' => 'Se compró escalera nueva'])->assertSessionHasNoErrors();
        $this->assertTrue($averia->fresh()->isClosed());
        $this->actingAs($tech)->post(route('incidents.comment', $averia), ['comment' => 'Gracias'])->assertSessionHasErrors('comment');

        // historia y archivos de solo inserción
        $this->expectException(LogicException::class);
        IncidentEvent::firstOrFail()->delete();
    }

    public function test_files_are_checked_by_kind_and_size(): void
    {
        $tech = $this->staff('tecnico');
        config(['portalkn.incidents.max_photo_kb' => 1]);
        $this->actingAs($tech)->post(route('incidents.store'), [
            'type' => 'general', 'title' => 'Prueba', 'description' => 'Archivo no permitido',
            'files' => [UploadedFile::fake()->create('programa.exe', 10, 'application/octet-stream')],
        ])->assertSessionHasErrors('files.0');
        $this->actingAs($tech)->post(route('incidents.store'), [
            'type' => 'general', 'title' => 'Prueba', 'description' => 'Foto muy grande',
            'files' => [UploadedFile::fake()->create('grande.jpg', 50, 'image/jpeg')],
        ])->assertSessionHasErrors('files');
        $this->assertSame(0, IncidentReport::count());
        $this->assertSame(0, IncidentFile::count());
    }

    public function test_accident_notifies_management_right_away(): void
    {
        config(['portalkn.push.credentials' => $this->firebaseCredentials()]);
        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'tok', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => Http::response(['name' => 'ok']),
        ]);
        $manager = $this->staff('gerente');
        DeviceToken::issue($manager, 'Teléfono gerencia', '1.1.0')[0]->forceFill(['fcm_token' => 'fcm-gerente'])->save();
        $secretary = $this->staff('secretaria');
        DeviceToken::issue($secretary, 'Teléfono oficina', '1.1.0')[0]->forceFill(['fcm_token' => 'fcm-oficina'])->save();

        $this->actingAs($this->staff('tecnico'))->post(route('incidents.store'), [
            'type' => 'accidente', 'title' => 'Caída de escalera', 'description' => 'Golpe en la rodilla, ya en el médico',
        ])->assertSessionHasNoErrors();

        Http::assertSent(fn ($r) => str_contains($r->url(), 'messages:send') && $r['message']['token'] === 'fcm-gerente'
            && $r['message']['android']['notification']['channel_id'] === 'avisos');
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'messages:send') && $r['message']['token'] === 'fcm-oficina');
    }

    /* ------------------------------ app ------------------------------ */

    public function test_app_my_account_endpoints(): void
    {
        Carbon::setTestNow('2026-11-23 10:00:00');
        $tech = $this->staff('tecnico', ['hire_date' => '2024-05-10', 'phone' => '809-555-0199']);
        $token = $this->token($tech);
        $other = DeviceToken::issue($tech, 'Teléfono viejo', '1.0.0')[0];

        $this->api($token)->getJson('/api/mobile/v1/profile')->assertOk()
            ->assertJsonPath('data.employee.phone', '809-555-0199')->assertJsonPath('data.employee.hire_date', '2024-05-10')
            ->assertJsonPath('data.metrics.enabled', true)->assertJsonPath('data.metrics.items.0.key', 'sla');
        $this->actingAs($tech)->get(route('my-profile'))->assertOk()->assertSee('Métricas y Bonificaciones')->assertSee('bonificaciones mensuales y trimestrales');

        $this->api($token)->getJson('/api/mobile/v1/leave')->assertOk()->assertJsonPath('balance.entitled', 14);
        $id = $this->api($token)->postJson('/api/mobile/v1/leave', ['type' => 'permiso_personal', 'start_date' => '2026-11-28', 'reason' => 'Diligencia bancaria'])
            ->assertCreated()->assertJsonPath('data.days', 1)->json('data.id');
        $this->api($token)->postJson('/api/mobile/v1/leave/'.$id.'/cancel')->assertOk()->assertJsonPath('data.status', 'cancelled');

        $incident = $this->api($token)->post('/api/mobile/v1/incidents', [
            'type' => 'averia', 'title' => 'ONT sin luz', 'description' => 'La ONT del almacén no enciende',
            'files' => [UploadedFile::fake()->createWithContent('ont.jpg', base64_decode(self::JPEG))],
        ])->assertCreated()->assertJsonPath('data.files.0.kind', 'photo')->json('data');
        $this->api($token)->post('/api/mobile/v1/incidents/'.$incident['id'].'/comments', ['comment' => 'Ya se cambió el adaptador'])->assertCreated();
        $this->api($token)->getJson('/api/mobile/v1/incidents')->assertOk()->assertJsonPath('data.0.code', $incident['code']);
        $this->api($token)->get('/api/mobile/v1/incidents/'.$incident['id'].'/files/'.$incident['files'][0]['id'])->assertOk();

        // otro técnico no ve el reporte
        $this->api($this->token($this->staff('tecnico')))->getJson('/api/mobile/v1/incidents/'.$incident['id'])->assertNotFound();

        // contraseña: este teléfono sigue, los demás se cierran
        $this->api($token)->postJson('/api/mobile/v1/password', ['current_password' => 'mala', 'password' => 'Nueva-Clave-2027', 'password_confirmation' => 'Nueva-Clave-2027'])
            ->assertStatus(422);
        $this->api($token)->postJson('/api/mobile/v1/password', ['current_password' => self::PASSWORD, 'password' => 'Nueva-Clave-2027', 'password_confirmation' => 'Nueva-Clave-2027'])
            ->assertOk()->assertJsonPath('other_devices_closed', 1);
        $this->assertTrue(Hash::check('Nueva-Clave-2027', $tech->fresh()->password));
        $this->assertNotNull($other->fresh()->revoked_at);
        $this->api($token)->getJson('/api/mobile/v1/me')->assertOk();
    }

    /* ------------------------------ volantes (SICF) ------------------------------ */

    public function test_payslips_come_live_from_sicf_only_for_the_own_employee(): void
    {
        $tech = $this->staff('tecnico', ['sicf_employee_id' => 57]);
        $token = $this->token($tech);

        // sin conexión configurada
        config(['portalkn.sicf.base_url' => null, 'portalkn.sicf.outbound_secret' => null]);
        $this->api($token)->getJson('/api/mobile/v1/payslips')->assertOk()->assertJsonPath('status', 'not_configured');

        config(['portalkn.sicf.base_url' => 'http://sicf.test', 'portalkn.sicf.outbound_secret' => self::SECRET]);
        Http::fake([
            'sicf.test/api/portal/v1/employees*' => Http::response(['success' => true, 'data' => []]),
            'sicf.test/api/portal/v1/payslips/9*' => Http::response(['success' => true, 'data' => [
                'id' => 9, 'period' => '1ra quincena noviembre 2026', 'pay_date' => '2026-11-15', 'gross' => 15000, 'deductions' => 1200.5, 'net' => 13799.5,
                'earnings' => [['concept' => 'Salario', 'amount' => 15000]], 'deductions_detail' => [['concept' => 'SFS', 'amount' => 456]],
            ]]),
            'sicf.test/api/portal/v1/payslips*' => Http::response(['success' => true, 'data' => [
                ['id' => 9, 'period' => '1ra quincena noviembre 2026', 'pay_date' => '2026-11-15', 'gross' => 15000, 'deductions' => 1200.5, 'net' => 13799.5],
            ]]),
        ]);
        $this->api($token)->getJson('/api/mobile/v1/payslips')->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('data.0.net', '13799.50');
        $this->api($token)->getJson('/api/mobile/v1/payslips/9')->assertOk()->assertJsonPath('data.earnings.0.concept', 'Salario');
        $this->actingAs($tech)->get(route('account.payslip', 9))->assertOk()->assertSee('13,799.50');
        Http::assertSent(fn ($r) => str_contains($r->url(), 'employee_id=57') && $r->hasHeader('X-KN-Signature') && $r->hasHeader('X-KN-Client', 'portal-kn'));

        // ficha sin enlazar con la nómina
        $unlinked = $this->staff('tecnico');
        $this->actingAs($unlinked)->get(route('account.payslips'))->assertOk()->assertSee('aún no está enlazada');
    }

    public function test_sicf_reads_approved_leave_with_signature(): void
    {
        config(['portalkn.integration_clients' => ['sicf-rd' => self::SECRET]]);
        $employee = Employee::factory()->create(['sicf_employee_id' => 57]);
        $user = $this->userWithRoles('tecnico');
        LeaveRequest::create(['employee_id' => $employee->id, 'user_id' => $user->id, 'type' => 'vacaciones', 'start_date' => '2026-12-07',
            'end_date' => '2026-12-12', 'days' => 6, 'reason' => 'Privado', 'status' => 'approved']);
        LeaveRequest::create(['employee_id' => $employee->id, 'user_id' => $user->id, 'type' => 'otro', 'start_date' => '2026-12-20',
            'end_date' => '2026-12-20', 'days' => 1, 'reason' => 'Privado', 'status' => 'pending']);

        $this->getJson('/api/v1/leave-requests')->assertStatus(401);
        $res = $this->signed('/api/v1/leave-requests')->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.sicf_employee_id', 57)->assertJsonPath('data.0.days', 6);
        $this->assertArrayNotHasKey('reason', $res->json('data.0'));
    }

    /* ------------------------------ apoyo ------------------------------ */

    private function signed(string $uri): TestResponse
    {
        $headers = RequestSigner::headers('sicf-rd', self::SECRET, 'GET', $uri, '');

        return $this->call('GET', $uri, [], [], [], $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json']));
    }

    private function firebaseCredentials(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $path = sys_get_temp_dir().'/kn-firebase-'.uniqid().'.json';
        file_put_contents($path, json_encode(['project_id' => 'kamsys-prueba', 'client_email' => 'push@kamsys-prueba.iam.gserviceaccount.com', 'private_key' => $pem]));

        return $path;
    }
}
