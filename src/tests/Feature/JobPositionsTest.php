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
}
