<?php

namespace Tests\Feature;

use App\Domain\People\JobPositions;
use App\Domain\Recruitment\Bank;
use App\Domain\Recruitment\Instrument;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Models\Recruitment\Assessment;
use App\Models\Recruitment\Test;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/** 2.47 · Perfiles de puesto: carga, enlace con pruebas y empleados, y compatibilidad de estilo con el puesto. */
class JobPositionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    /** Perfiles sintéticos (el archivo real de la empresa no va en el repositorio). */
    private function positions(): array
    {
        return ['format' => 'kn-job-positions', 'version' => '1.0', 'positions' => [
            ['code' => 'JEFE', 'name' => 'Jefe de prueba', 'area' => 'Dirección', 'reports_to' => 'Dirección', 'mission' => 'Dirigir la prueba.',
                'decides' => ['Compras pequeñas'], 'not_decides' => ['Despidos'], 'style' => ['ideal' => ['D' => 40, 'I' => 20, 'S' => 10, 'C' => 30]]],
            ['code' => 'secre', 'name' => 'Secretaria de prueba', 'reports_to_code' => 'JEFE', 'mission' => 'Atender y cobrar.',
                'responsibilities' => [['code' => 'M-01', 'name' => 'Apertura de caja', 'when' => '8:30'], 'Cierre diario'],
                'never' => ['Prestar su usuario.'], 'requirements' => ['education' => 'Bachiller', 'knowledge' => ['Caja', 'ITBIS']],
                'competencies' => [['name' => 'Integridad', 'level' => 9, 'description' => 'Registra la realidad.']],
                'style' => ['ideal' => ['D' => 10, 'I' => 25, 'S' => 35, 'C' => 30], 'why' => 'Servicio y exactitud.'], 'test_code' => 'PRUEBA-ESTILO'],
        ]];
    }

    private function definition(): array
    {
        $d = json_decode(file_get_contents(base_path('tests/fixtures/recruitment_instrument.json')), true);
        $d['code'] = 'PRUEBA-ESTILO';
        $d['position'] = 'SECRE';
        $d['sections'][] = ['id' => 'G', 'name' => 'Estilo de trabajo (no puntúa)'];
        foreach (range(51, 54) as $n) {
            $d['items'][] = ['id' => $n, 'section' => 'G', 'text' => "Estilo $n", 'unscored' => true, 'critical' => false,
                'options' => array_map(fn ($i) => ['key' => 'ABCD'[$i], 'text' => "Frase $i", 'score' => 0, 'style' => 'DISC'[$i]], range(0, 3))];
        }

        return $d;
    }

    public function test_import_normalizes_links_hierarchy_and_validates(): void
    {
        $admin = $this->userWithRoles('superusuario');
        $svc = app(JobPositions::class);
        $r = $svc->import($admin, $this->positions());
        $this->assertSame(['created' => 2, 'updated' => 0, 'tests' => 0], $r);
        $secre = JobPosition::where('code', 'SECRE')->firstOrFail();
        $this->assertSame('JEFE', $secre->reportsTo->code);
        $this->assertSame(5, $secre->definition['competencies'][0]['level']);   // se limita a 1–5
        $this->assertSame('Cierre diario', $secre->definition['responsibilities'][1]['name']);
        $this->assertSame(['S', 'C'], [$secre->definition['style']['primary'], $secre->definition['style']['secondary']]);

        // Si la prueba llega después, se enlaza al importarla; y al recargar los perfiles se actualizan sin duplicar
        $v = app(Bank::class)->importTest($admin, $this->definition());
        $this->assertSame($secre->id, $v->test->job_position_id);
        $p = $this->positions();
        $p['positions'][1]['name'] = 'Secretaria (Caja)';
        $this->assertSame(['created' => 0, 'updated' => 2, 'tests' => 1], $svc->import($admin, $p));
        $this->assertSame('Secretaria (Caja)', $secre->fresh()->name);

        foreach ([['positions' => [['code' => 'X1', 'name' => 'A'], ['code' => 'x1', 'name' => 'B']]], ['positions' => [['name' => 'Sin código']]],
            ['positions' => [['code' => 'MAL', 'name' => 'Mal', 'style' => ['ideal' => ['D' => 50, 'I' => 10, 'S' => 10, 'C' => 10]]]]], ['otra' => 1]] as $bad) {
            try {
                $svc->import($admin, $bad);
                $this->fail('Debió rechazar el archivo');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertSame(2, JobPosition::count());
    }

    public function test_style_fit_is_orientation_from_0_to_100(): void
    {
        $ideal = ['D' => 10, 'I' => 25, 'S' => 35, 'C' => 30];
        $this->assertSame(['score' => 100, 'level' => 'alta', 'label' => 'Compatibilidad alta'], JobPositions::fit($ideal, $ideal));
        $this->assertSame(65, JobPositions::fit($ideal, ['D' => 0, 'I' => 0, 'S' => 50, 'C' => 50])['score']);
        $this->assertSame('baja', JobPositions::fit($ideal, ['D' => 100, 'I' => 0, 'S' => 0, 'C' => 0])['level']);
        $this->assertNull(JobPositions::fit($ideal, ['D' => 0, 'I' => 0, 'S' => 0, 'C' => 0]));
        $this->assertNull(JobPositions::fit(null, $ideal));
        $this->assertSame(['D' => 0, 'I' => 0, 'S' => 75, 'C' => 25], JobPositions::evaluationShares(['counts' => ['S' => 3, 'C' => 1], 'answered' => 4]));
    }

    public function test_pages_permissions_assignment_and_selection_flow(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        $file = UploadedFile::fake()->createWithContent('perfiles.json', json_encode($this->positions()));
        $this->actingAs($hr)->post(route('people.positions.import'), ['file' => $file])->assertSessionHasNoErrors();
        $this->actingAs($hr)->get(route('people.positions.index'))->assertOk()->assertSee('Secretaria de prueba')->assertSee('Jefe de prueba');
        $secre = JobPosition::where('code', 'SECRE')->firstOrFail();
        $this->actingAs($hr)->get(route('people.positions.show', $secre))->assertOk()->assertSee('Atender y cobrar.')->assertSee('Apertura de caja')
            ->assertSee('Prestar su usuario.')->assertSee('Reporta a')->assertSee('Jefe de prueba')->assertSee('Servicio y exactitud.');
        $this->actingAs($hr)->post(route('people.positions.import'), ['file' => UploadedFile::fake()->createWithContent('x.json', '{"a":1}')])->assertSessionHasErrors('file');

        // Sin permiso
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('people.positions.index'))->assertForbidden();
        $this->actingAs($this->userWithRoles('encargado'))->get(route('people.positions.show', $secre))->assertOk();
        $this->actingAs($this->userWithRoles('encargado'))->post(route('people.positions.import'), ['file' => $file])->assertForbidden();
        $this->assertNotNull(\App\Models\Role::where('slug', 'soporte')->first());

        // Prueba con puesto: el informe compara el estilo con el del puesto
        $admin = $this->userWithRoles('superusuario');
        $bank = app(Bank::class);
        $v = $bank->importTest($admin, $this->definition());
        $this->assertSame([], $bank->publish($admin, $v));
        $this->actingAs($hr)->get(route('recruitment.bank'))->assertOk()->assertSee('puesto: <b>Secretaria de prueba</b>', false);
        $this->actingAs($hr)->post(route('recruitment.store'), ['name' => 'Rosa Candidata', 'test_version_id' => $v->id])->assertRedirect();
        $a = Assessment::firstOrFail();
        $answers = ['51' => 'C', '52' => 'C', '53' => 'C', '54' => 'D'];   // S, S, S, C
        foreach (Instrument::itemsById($v->fresh()->definition) as $id => $it) {
            if (empty($it['unscored'])) {
                $answers[(string) $id] = Instrument::bestKey($it);
            }
        }
        $a->forceFill(['status' => 'started', 'started_at' => now(), 'deadline_at' => now()->addMinutes(45), 'answers' => $answers])->save();
        app(\App\Domain\Recruitment\Assessments::class)->submit($a);
        $this->actingAs($hr)->get(route('recruitment.show', $a))->assertOk()->assertSee('Perfil del puesto: Secretaria de prueba')->assertSee('Compatibilidad media · 60%');
        $this->actingAs($hr)->get(route('recruitment.interview', $a))->assertOk()->assertSee('Comparado con el perfil de');

        // Al enlazar con la ficha, el empleado recibe el puesto de la prueba
        $e = Employee::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Empleada', 'job_position_id' => null]);
        $this->actingAs($hr)->post(route('recruitment.link', $a), ['employee_id' => $e->id])->assertSessionHasNoErrors();
        $this->assertSame($secre->id, $e->fresh()->job_position_id);
        $this->actingAs($hr)->get(route('people.employees.show', $e))->assertOk()->assertSee('Perfil de puesto')->assertSee('ver el perfil');
        $this->actingAs($hr)->get(route('people.positions.show', $secre))->assertSee('Empleados en este puesto (1)');

        // Asignar o quitar a mano, y enlazar otra prueba
        $jefe = JobPosition::where('code', 'JEFE')->firstOrFail();
        $this->actingAs($hr)->put(route('people.employees.position', $e), ['job_position_id' => $jefe->id])->assertSessionHasNoErrors();
        $this->assertSame($jefe->id, $e->fresh()->job_position_id);
        $this->actingAs($this->userWithRoles('encargado'))->put(route('people.employees.position', $e), ['job_position_id' => null])->assertForbidden();
        $this->actingAs($hr)->put(route('recruitment.bank.position', Test::firstOrFail()), ['job_position_id' => $jefe->id])->assertSessionHasNoErrors();
        $this->assertSame($jefe->id, Test::firstOrFail()->job_position_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'people.position_assigned']);

        // «Mi puesto»: cada persona ve el de su ficha
        $u = $this->userWithRoles('tecnico');
        $this->actingAs($u)->get(route('my-position'))->assertNotFound();
        $u->forceFill(['employee_id' => $e->id])->save();
        $this->actingAs($u->fresh())->get(route('my-position'))->assertOk()->assertSee('Jefe de prueba')->assertDontSee('Empleados en este puesto');
        $this->actingAs($u->fresh())->get(route('my-profile'))->assertOk()->assertSee('ver mi perfil de puesto');
    }

    /** 2.50 · Perfil de reclutamiento sintético (el de la empresa se carga desde el portal). */
    private function recruitment(string $position = 'SECRE'): array
    {
        return ['format' => 'kn-job-recruitment', 'position' => $position, 'recruitment' => [
            'title' => 'Secretaria (vacante)',
            'ad' => ['headline' => 'Buscamos secretaria', 'intro' => 'Atiende clientes.', 'highlight' => 'Sin experiencia',
                'looking_for' => ['Bachiller', ''], 'offer' => ['Curso inicial sin costo'], 'how_to_apply' => 'WhatsApp al [número de la empresa]'],
            'candidate' => [['aspect' => 'Formación', 'required' => 'Bachiller', 'desirable' => 'Contabilidad']],
            'benefits' => [['name' => 'Beneficios de ley', 'detail' => 'Desde la firma'], 'Bonificación'],
            'conditions' => [['name' => 'Salario', 'detail' => 'RD$[monto] mensual']],
            'process' => [['step' => '1. Recepción', 'what' => 'Datos', 'who' => 'Secretaría', 'looks_for' => 'Datos completos'], ['step' => '2. Entrevista']],
            'course' => ['intro' => 'Formativo.', 'rules' => [['title' => 'Sin pago.', 'detail' => 'Monto fijo si hay transporte.']]],
            'interview_questions' => ['¿Qué haría con un cliente molesto?'],
            'path' => [['stage' => 'Curso', 'relation' => 'Sin contrato', 'does' => 'Aprende']],
            'internal_notes' => [['title' => 'Riesgo legal', 'detail' => 'Nota solo para RR. HH. [no completar]']],
        ]];
    }

    public function test_recruitment_profile_load_view_ad_permissions_and_kept_on_reimport(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        app(JobPositions::class)->import($hr, $this->positions());
        $secre = JobPosition::where('code', 'SECRE')->firstOrFail();
        $jefe = JobPosition::where('code', 'JEFE')->firstOrFail();

        // Sin perfil: no hay anuncio
        $this->actingAs($hr)->get(route('people.positions.ad', $secre))->assertNotFound();
        $this->actingAs($hr)->get(route('people.positions.show', $secre))->assertOk()->assertSee('Cargar el perfil de reclutamiento');

        $file = fn ($d) => UploadedFile::fake()->createWithContent('rec.json', json_encode($d));
        $this->actingAs($hr)->post(route('people.positions.recruitment', $secre), ['file' => $file($this->recruitment())])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, '[monto]') && str_contains($m, '[número de la empresa]') && ! str_contains($m, '[no completar]'));
        $rec = $secre->fresh()->definition['recruitment'];
        $this->assertSame(['Bachiller'], $rec['ad']['looking_for']);
        $this->assertSame('Bonificación', $rec['benefits'][1]['name']);
        $this->assertSame('', $rec['process'][1]['who']);
        $this->assertEqualsCanonicalizing(['[número de la empresa]', '[monto]'], JobPositions::placeholders($rec));
        $this->assertDatabaseHas('audit_logs', ['action' => 'positions.recruitment_loaded']);

        // Otro puesto en el archivo, o un archivo que no es de reclutamiento
        $this->actingAs($hr)->post(route('people.positions.recruitment', $jefe), ['file' => $file($this->recruitment())])->assertSessionHasErrors('recruitment');
        $this->actingAs($hr)->post(route('people.positions.recruitment', $jefe), ['file' => $file(['format' => 'kn-job-positions'])])->assertSessionHasErrors('recruitment');
        $this->actingAs($hr)->post(route('people.positions.recruitment', $jefe), ['file' => $file(['format' => 'kn-job-recruitment', 'recruitment' => ['title' => 'Vacío']])])->assertSessionHasErrors('recruitment');
        $this->assertNull($jefe->fresh()->definition['recruitment'] ?? null);

        // Recursos humanos ve todo, con las notas internas; el anuncio nunca las muestra
        $this->actingAs($hr)->get(route('people.positions.show', $secre))->assertOk()->assertSee('Reclutamiento · Secretaria (vacante)')
            ->assertSee('Bachiller')->assertSee('Contabilidad')->assertSee('2. Entrevista')->assertSee('Sin pago.')->assertSee('¿Qué haría con un cliente molesto?')
            ->assertSee('Notas internas para quien contrata')->assertSee('Nota solo para RR. HH.')->assertSee('[monto]');
        $this->actingAs($hr)->get(route('people.positions.ad', $secre))->assertOk()->assertSee('Buscamos secretaria')->assertSee('Curso inicial sin costo')
            ->assertSee('Falta completar antes de publicar')->assertDontSee('Nota solo para RR. HH.')->assertDontSee('Riesgo legal');
        $this->actingAs($hr)->get(route('people.positions.index'))->assertSee('anuncio')->assertSee('por completar');

        // El encargado ve el perfil y el anuncio, pero no las notas internas ni puede cargarlo
        $enc = $this->userWithRoles('encargado');
        $this->actingAs($enc)->get(route('people.positions.show', $secre))->assertOk()->assertSee('Reclutamiento')->assertDontSee('Nota solo para RR. HH.')
            ->assertDontSee('Cargar el perfil de reclutamiento')->assertDontSee('Reemplazar el perfil de reclutamiento');
        $this->actingAs($enc)->get(route('people.positions.ad', $secre))->assertOk();
        $this->actingAs($enc)->post(route('people.positions.recruitment', $secre), ['file' => $file($this->recruitment())])->assertForbidden();
        $this->actingAs($enc)->get(route('people.positions.recruitment.download', $secre))->assertForbidden();
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('people.positions.ad', $secre))->assertForbidden();

        // «Mi puesto» no muestra el reclutamiento
        $e = Employee::factory()->create(['job_position_id' => $secre->id]);
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => $e->id])->save();
        $this->actingAs($u->fresh())->get(route('my-position'))->assertOk()->assertSee('Secretaria de prueba')->assertDontSee('2. Entrevista')->assertDontSee('Sin pago.');

        // Descargar el JSON para corregirlo; al recargar los perfiles de puesto el reclutamiento se conserva
        $json = $this->actingAs($hr)->get(route('people.positions.recruitment.download', $secre))->assertOk()->streamedContent();
        $this->assertSame('SECRE', json_decode($json, true)['position']);
        app(JobPositions::class)->import($hr, $this->positions());
        $this->assertSame('Secretaria (vacante)', $secre->fresh()->definition['recruitment']['title']);

        // Con otro código, marcándolo; luego quitarlo
        $this->actingAs($hr)->post(route('people.positions.recruitment', $jefe), ['file' => $file($this->recruitment()), 'other_code' => '1'])->assertSessionHasNoErrors();
        $this->actingAs($hr)->delete(route('people.positions.recruitment.remove', $jefe))->assertSessionHasNoErrors();
        $this->assertNull($jefe->fresh()->definition['recruitment']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'positions.recruitment_removed']);
    }
}

