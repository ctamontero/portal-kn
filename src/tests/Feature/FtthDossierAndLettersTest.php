<?php

namespace Tests\Feature;

use App\Domain\SelfService\LeaveService;
use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\LeaveRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** 2.16 · Datos técnicos FTTH, expediente para el INDOTEL, búsqueda por código y cartas de vacaciones en PDF. */
class FtthDossierAndLettersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_technical_data_fiber_length_search_and_dossier(): void
    {
        $super = $this->userWithRoles('superusuario');
        $this->actingAs($super)->post(route('ftth.elements.store'), ['type' => 'olt', 'code' => 'olt-1', 'name' => 'Cabecera Andrés', 'status' => 'active',
            'latitude' => '18.4400', 'longitude' => '-69.6300', 'brand' => 'Huawei', 'model' => 'MA5800-X7', 'datasheet_url' => 'https://example.com/olt.pdf',
            'installed_at' => '2025-01-10', 'mounting' => 'interior'])->assertSessionHasNoErrors();
        $olt = FtthElement::where('code', 'OLT-1')->firstOrFail();
        $this->post(route('ftth.elements.store'), ['type' => 'cable', 'name' => 'Troncal 1', 'status' => 'active', 'network_level' => 'feeder', 'parent_id' => $olt->id,
            'cable_type' => 'adss', 'fiber_count' => 48, 'slack_m' => 30, 'geometry' => json_encode([[18.4400, -69.6300], [18.4500, -69.6300]])])->assertSessionHasNoErrors();
        $cable = FtthElement::where('name', 'Troncal 1')->firstOrFail();
        $this->assertEqualsWithDelta(1112, $cable->length_m, 3);          // 0.01° de latitud ≈ 1,112 m
        $this->assertSame($cable->length_m + 30, $cable->cableMeters());
        $this->assertEqualsWithDelta(($cable->length_m + 30) * 48 / 1000, $cable->fiberKm(), 0.001);
        $this->post(route('ftth.elements.store'), ['type' => 'distribucion', 'code' => 'fdb-1', 'status' => 'active', 'latitude' => '18.45', 'longitude' => '-69.63',
            'network_level' => 'distribution', 'parent_id' => $cable->id, 'total_ports' => 8, 'splice_capacity' => 24, 'splices_used' => 12, 'brand' => 'Furukawa', 'model' => 'FDB-24'])->assertSessionHasNoErrors();
        $fdb = FtthElement::where('code', 'FDB-1')->firstOrFail();
        $this->post(route('ftth.elements.store'), ['type' => 'nap', 'code' => 'nap-1', 'status' => 'active', 'latitude' => '18.4505', 'longitude' => '-69.6305',
            'total_ports' => 16, 'network_level' => 'access', 'parent_id' => $fdb->id])->assertSessionHasNoErrors();
        $this->put(route('ftth.elements.update', $fdb), ['type' => 'distribucion', 'code' => 'FDB-1', 'status' => 'active', 'latitude' => '18.45', 'longitude' => '-69.63',
            'total_ports' => 8, 'parent_id' => $fdb->id])->assertSessionHasErrors('type');   // no se alimenta de sí misma
        $this->get(route('ftth.elements.show', $cable))->assertOk()->assertSee('48 hilos')->assertSee('Alimentación');

        // factibilidad por código de elemento
        $this->getJson(route('ftth.feasibility', ['q' => 'NAP-1']))->assertOk()->assertJsonPath('element', 'NAP-1');

        // expediente
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('ftth.dossier'))->assertForbidden();
        $this->actingAs($super)->get(route('ftth.dossier'))->assertOk()->assertSee('Planta externa por nivel')->assertSee('Alimentación / transporte');
        $this->put(route('ftth.dossier.save'), ['service' => 'Acceso a Internet por fibra óptica (FTTH, GPON)', 'province' => 'Santo Domingo', 'municipality' => 'Boca Chica',
            'districts' => 'Andrés', 'start_date' => '2025-02-01', 'engineer' => 'Ing. Prueba', 'description' => 'Red GPON de prueba.'])->assertSessionHasNoErrors();
        $res = $this->get(route('ftth.dossier.download'))->assertOk();
        $path = $res->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $this->assertCount(5, $names);
        $pdf = $zip->getFromName(collect($names)->first(fn ($n) => str_ends_with($n, '.pdf')));
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('%%EOF', $pdf);
        $this->assertStringContainsString('MA5800-X7', $pdf);
        $kml = $zip->getFromName(collect($names)->first(fn ($n) => str_ends_with($n, '.kml')));
        $this->assertNotFalse(simplexml_load_string($kml));
        $this->assertStringContainsString('Troncal 1', $kml);
        $csv = $zip->getFromName(collect($names)->first(fn ($n) => str_contains($n, 'tramos')));
        $this->assertStringContainsString('Troncal 1', $csv);
        $zip->close();
        $this->assertDatabaseHas('audit_logs', ['action' => 'ftth.dossier_exported']);
    }

    public function test_vacation_letters_request_approval_deferred_and_denial(): void
    {
        Carbon::setTestNow('2026-11-26 09:00:00');
        $e = Employee::factory()->create(['hire_date' => '2025-10-01', 'first_name' => 'Wendy', 'last_name' => 'Zapata', 'position_title' => 'Secretaria']);
        $wendy = $this->userWithRoles('secretaria');
        $wendy->forceFill(['employee_id' => $e->id])->save();
        $manager = $this->userWithRoles('gerente');
        $other = User::factory()->create();

        $this->actingAs($wendy)->post(route('account.leave.store'), ['type' => 'vacaciones', 'start_date' => '2026-12-22', 'reason' => 'Solicitud de vacaciones.'])->assertSessionHasNoErrors();
        $leave = LeaveRequest::firstOrFail();
        $this->assertSame('2026-12-22', $leave->requested_start_date->toDateString());
        $pdf = $this->get(route('account.leave.letter', [$leave, 'solicitud']))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->get(route('account.leave.letter', [$leave, 'respuesta']))->assertNotFound();   // aún sin decisión
        $this->actingAs($other)->get(route('account.leave.letter', [$leave, 'solicitud']))->assertNotFound();

        // diferida: la gerencia cambia la fecha y aprueba
        $this->actingAs($manager)->put(route('people.leave.reschedule', $leave), ['start_date' => '2027-01-11', 'note' => 'Cierre de año'])->assertSessionHasNoErrors();
        $this->put(route('people.leave.decide', $leave), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->assertSame('diferida', $leave->fresh()->letterKind());
        $this->assertSame('2026-12-22', $leave->fresh()->requested_start_date->toDateString());
        $this->get(route('people.leave.index', ['estado' => 'approved']))->assertSee('Aprobación de vacaciones diferidas (PDF)');
        $this->assertStringStartsWith('%PDF', $this->get(route('people.leave.letter', [$leave, 'respuesta']))->assertOk()->getContent());

        // aprobada en la fecha pedida y denegada
        $ok = LeaveRequest::create(['employee_id' => $e->id, 'user_id' => $wendy->id, 'type' => 'vacaciones', 'start_date' => '2027-03-01', 'end_date' => '2027-03-02',
            'days' => 2, 'requested_start_date' => '2027-03-01', 'requested_end_date' => '2027-03-02', 'requested_days' => 2, 'reason' => 'x', 'status' => 'approved',
            'decided_by' => $manager->id, 'decided_at' => now()]);
        $this->assertSame('aprobacion', $ok->letterKind());
        $no = LeaveRequest::create(['employee_id' => $e->id, 'user_id' => $wendy->id, 'type' => 'vacaciones', 'start_date' => '2027-04-01', 'end_date' => '2027-04-01',
            'days' => 1, 'reason' => 'x', 'status' => 'rejected', 'decided_by' => $manager->id, 'decided_at' => now(), 'decision_note' => 'Temporada alta']);
        $this->assertSame('denegacion', $no->letterKind());
        foreach ([$ok, $no] as $l) {
            $this->assertStringStartsWith('%PDF', $this->actingAs($wendy)->get(route('account.leave.letter', [$l, 'respuesta']))->assertOk()->getContent());
        }
        $this->assertNotNull(app(\App\Domain\SelfService\LeaveLetters::class)->returnDate($ok));

        // 2.17 · el empleado ve la respuesta más reciente arriba, con su carta, y un aviso en las demás pantallas
        $this->actingAs($wendy)->get(route('account.leave'))->assertOk()
            ->assertSee('id="respuesta"', false)->assertSee('Denegación de vacaciones')->assertSee('Temporada alta')
            ->assertSee(route('account.leave.letter', [$no, 'respuesta']), false);
        $this->get(route('account.payslips'))->assertSee('La gerencia respondió su solicitud de vacaciones');
        $this->actingAs($other)->get(route('account.payslips'))->assertDontSee('La gerencia respondió');
        $this->assertTrue(LeaveService::isWorkday($e, Carbon::parse('2027-03-03')));
    }
}
