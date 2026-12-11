<?php

namespace Tests\Feature;

use App\Domain\Identity\AccessControlException;
use App\Domain\Identity\AccessControlService;
use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\FtthNapCheck;
use App\Models\FtthPhoto;
use App\Models\FtthPort;
use App\Models\FtthReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.38 · Reporte FTTH del técnico (app) → revisión del administrador → mapa FTTH; usuario admin protegido. */
class FtthTechReportTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    private function token(User $u): array
    {
        $t = $this->postJson('/api/mobile/v1/login', ['username' => $u->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])->assertCreated()->json('token');

        return ['Authorization' => 'Bearer '.$t, 'Accept' => 'application/json'];
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('caja.jpg', base64_decode(self::JPEG));
    }

    public function test_technician_reports_naps_and_the_admin_incorporates_them_into_the_map(): void
    {
        $e = Employee::factory()->create(['first_name' => 'Juan', 'last_name' => 'Técnico']);
        $tech = $this->userWithRoles('tecnico');
        $tech->forceFill(['employee_id' => $e->id])->save();
        $nap = FtthElement::create(['type' => 'nap', 'code' => 'NAP-012', 'geometry_type' => 'Point', 'geometry' => [-69.64, 18.45], 'status' => 'active',
            'latitude' => 18.4500, 'longitude' => -69.6400, 'total_ports' => 4, 'reserved_ports' => 0]);
        $mufa = FtthElement::create(['type' => 'mufa', 'code' => 'MUFA-3', 'geometry_type' => 'Point', 'geometry' => [-69.641, 18.451], 'status' => 'active',
            'latitude' => 18.4510, 'longitude' => -69.6410]);
        FtthPort::create(['ftth_element_id' => $nap->id, 'port' => 1, 'active_key' => FtthPort::key($nap->id, 1), 'status' => 'active', 'nic' => 'NIC1', 'client_name' => 'Ana']);
        $h = $this->token($tech);

        // factibilidad y puertos de la NAP
        $this->withHeaders($h)->getJson('/api/mobile/v1/ftth/feasibility?lat=18.4501&lng=-69.6401')->assertOk()->assertJsonPath('data.naps.0.code', 'NAP-012');
        $this->withHeaders($h)->getJson("/api/mobile/v1/ftth/naps/{$nap->id}/ports")->assertOk()->assertJsonCount(4, 'data.ports');

        // actualizar NAP existente: puertos uno por uno, tapa rota, potencia baja, ubicación real
        $r1 = $this->withHeaders($h)->post('/api/mobile/v1/ftth/reports', ['kind' => 'update', 'ftth_element_id' => $nap->id, 'nap_name' => 'NAP-012',
            'latitude' => '18.4502', 'longitude' => '-69.6399', 'accuracy' => '8', 'ports' => json_encode(['1' => 'occupied', '2' => 'occupied', '3' => 'damaged', '4' => 'free']),
            'damage' => ['no_lid'], 'power_dbm' => '-28.5', 'client_uuid' => 'abc-1', 'photo' => $this->photo()])
            ->assertCreated()->json('data.id');
        $this->assertSame(['baja', 1], [FtthReport::find($r1)->power_level, FtthReport::find($r1)->free_ports]);
        // reenvío desde la cola sin conexión: el mismo reporte
        $this->withHeaders($h)->post('/api/mobile/v1/ftth/reports', ['kind' => 'update', 'ftth_element_id' => $nap->id, 'client_uuid' => 'abc-1'])->assertCreated()->assertJsonPath('data.id', $r1);

        // NAP nueva: sin foto no; muy cerca de NAP-012 pregunta; confirmada sí
        $new = ['kind' => 'new', 'nap_name' => 'NAP-077', 'latitude' => '18.45015', 'longitude' => '-69.64005', 'accuracy' => '6', 'total_ports' => '16', 'free_ports' => '10',
            'feed_hint' => 'parece venir de la mufa de la esquina'];
        $this->withHeaders($h)->post('/api/mobile/v1/ftth/reports', $new)->assertStatus(422);
        $this->withHeaders($h)->post('/api/mobile/v1/ftth/reports', $new + ['photo' => $this->photo()])->assertStatus(409)->assertJsonPath('duplicates.0.code', 'NAP-012');
        $r2 = $this->withHeaders($h)->post('/api/mobile/v1/ftth/reports', $new + ['photo' => $this->photo(), 'confirm_new' => '1'])->assertCreated()->json('data.id');
        $r3 = $this->withHeaders($h)->post('/api/mobile/v1/ftth/reports', ['kind' => 'update', 'ftth_element_id' => $nap->id, 'free_ports' => '2'])->assertCreated()->json('data.id');
        $this->withHeaders($h)->getJson('/api/mobile/v1/ftth/reports')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.status', 'pending');
        $this->flushHeaders();

        // el técnico no revisa
        $this->actingAs($tech)->get(route('ftth.reports'))->assertForbidden();

        // el administrador revisa
        $admin = $this->userWithRoles('administrador');
        $this->actingAs($admin)->get(route('dashboard'))->assertSee('Reportes FTTH de técnicos');
        $this->get(route('ftth.reports'))->assertOk()->assertSee('NAP-077')->assertSee('Sin tapa o tapa rota');
        $this->get(route('ftth.reports.show', $r1))->assertOk()->assertSee('Aprobar e incorporar al mapa')->assertSee('MUFA-3');
        $this->get(route('ftth.reports.photo', $r1))->assertOk();
        $this->put(route('ftth.reports.approve', $r1), ['latitude' => '18.4502', 'longitude' => '-69.6399', 'parent_id' => $mufa->id,
            'apply' => ['ports', 'condition', 'power', 'location']])->assertSessionHasNoErrors();
        $nap->refresh();
        $this->assertSame(['damaged', 'baja', $mufa->id], [$nap->condition, $nap->power_level, $nap->parent_id]);
        $this->assertEqualsWithDelta(18.4502, (float) $nap->latitude, 0.00001);
        $this->assertSame(FtthNapCheck::UNREGISTERED, FtthPort::active()->where('ftth_element_id', $nap->id)->where('port', 2)->value('client_name'));
        $this->assertSame(FtthNapCheck::DAMAGED, FtthPort::active()->where('ftth_element_id', $nap->id)->where('port', 3)->value('client_name'));
        $this->assertSame(1, FtthPhoto::where('ftth_element_id', $nap->id)->count());
        $this->assertSame('approved', FtthReport::find($r1)->status);
        $this->put(route('ftth.reports.approve', $r1), [])->assertSessionHasErrors('report');   // ya revisado

        // la nueva entra al mapa con su fibra de origen
        $this->put(route('ftth.reports.approve', $r2), ['code' => 'NAP-077', 'name' => 'Calle 5', 'total_ports' => 16, 'splitter' => '1x16', 'parent_id' => $mufa->id])
            ->assertSessionHasNoErrors();
        $created = FtthElement::where('code', 'NAP-077')->firstOrFail();
        $this->assertSame(['nap', 16, '1x16', $mufa->id], [$created->type, (int) $created->total_ports, $created->splitter, $created->parent_id]);
        $this->assertSame($created->id, FtthReport::find($r2)->result_element_id);
        $this->get(route('ftth.elements.show', $created))->assertOk()->assertSee('Calle 5');

        $this->put(route('ftth.reports.reject', $r3), ['reason' => 'Ya está corregida'])->assertSessionHasNoErrors();
        $this->assertSame(['rejected', 'Ya está corregida'], [FtthReport::find($r3)->status, FtthReport::find($r3)->review_note]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ftth.report_approved']);
    }

    public function test_default_admin_user_is_created_and_only_a_superuser_can_change_it(): void
    {
        $this->artisan('portalkn:ensure-admin')->expectsOutputToContain('Usuario admin creado')->assertSuccessful();
        $admin = User::where('username', 'admin')->firstOrFail();
        $this->assertTrue($admin->hasRole('administrador'));
        $this->assertTrue($admin->hasPermission('ftth.reports'));
        $this->artisan('portalkn:ensure-admin')->expectsOutputToContain('ya existe')->assertSuccessful();

        $access = app(AccessControlService::class);
        $gerente = $this->userWithRoles('gerente');
        foreach ([fn () => $access->syncRoles($gerente, $admin, ['asistente']), fn () => $access->setOverride($gerente, $admin, 'ftth.view', 'deny', 'Prueba de cambio')] as $try) {
            try {
                $try();
                $this->fail('Un gerente no debe cambiar los permisos del usuario admin.');
            } catch (AccessControlException $e) {
                $this->assertStringContainsString('usuario admin', $e->getMessage());
            }
        }
        $root = $this->userWithRoles('superusuario');
        $access->setOverride($root, $admin, 'orders.view', 'allow', 'Lo pide la gerencia');
        $this->assertTrue($admin->fresh()->hasPermission('orders.view'));
    }
}
