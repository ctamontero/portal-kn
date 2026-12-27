<?php

namespace Tests\Feature;

use App\Domain\Training\Courses;
use App\Domain\Training\FieldEvaluations;
use App\Domain\Training\Progress;
use App\Models\Employee;
use App\Models\JobPosition;
use App\Models\Training\Attempt;
use App\Models\Training\Course;
use App\Models\Training\Enrollment;
use App\Models\Training\FieldEvaluation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/** 2.48 · Inducción: carga de cursos, lecciones con medios, quiz calificado en el servidor, automarcador y evaluación en campo. */
class TrainingTest extends TestCase
{
    use RefreshDatabase;

    private array $zips = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(Courses::root());
        foreach ($this->zips as $z) {
            @unlink($z);
        }
        parent::tearDown();
    }

    private function definition(string $code = 'IND-PRUEBA', string $kind = 'general', ?string $position = null): array
    {
        $q = fn ($id, $critical = false) => ['id' => $id, 'text' => "Pregunta $id", 'options' => ['Correcta', 'Mal 1', 'Mal 2', 'Mal 3'], 'answer' => 0, 'explain' => "Porque $id", 'critical' => $critical];

        return ['format' => 'kn-course', 'code' => $code, 'version' => '1.0', 'title' => "Curso $code", 'kind' => $kind, 'position' => $position,
            'description' => 'Curso de prueba.', 'pass_mark' => 80,
            'modules' => [
                ['title' => 'Empresa', 'video' => ['src' => 'media/bienvenida.mp4', 'caption' => 'Repaso de la sección', 'duration' => 185], 'lessons' => [
                    ['id' => 'bienvenida', 'title' => 'Bienvenida', 'minutes' => 4, 'summary' => 'Quiénes somos.', 'blocks' => [
                        ['type' => 'text', 'md' => "Hola **equipo**.\n\n<script>alert(1)</script>"],
                        ['type' => 'video', 'src' => 'media/bienvenida.mp4', 'caption' => 'Video de bienvenida', 'transcript' => 'Texto del video.'],
                        ['type' => 'sim', 'src' => 'media/sim.html', 'height' => 400, 'caption' => 'Simulación de caja'],
                        ['type' => 'steps', 'caption' => 'Pasos', 'items' => [['title' => 'Paso uno', 'md' => 'Haga esto.', 'image' => 'media/paso1.svg']]],
                        ['type' => 'callout', 'tone' => 'danger', 'title' => 'Nunca', 'md' => 'Cobrar al cliente.'],
                        ['type' => 'table', 'columns' => ['A', 'B'], 'rows' => [['1', '2']]]],
                        'quiz' => ['questions' => [$q('q1'), $q('q2', true)]]],
                    ['id' => 'normas', 'title' => 'Normas', 'blocks' => [['type' => 'text', 'md' => 'Puntualidad.']]],
                ]],
            ],
            'final_exam' => ['count' => 2, 'questions' => [$q('f1', true), $q('f2'), $q('f3')]],
            'field_evaluation' => ['title' => 'Evaluación práctica de prueba', 'instructions' => 'Observe una orden real.', 'pass' => 80, 'observations' => 60, 'sections' => [
                ['name' => 'Seguridad', 'items' => [['id' => 'epp', 'text' => 'Usa su EPP completo', 'critical' => true], ['id' => 'riesgos', 'text' => 'Revisa los riesgos']]],
                ['name' => 'Calidad', 'items' => [['id' => 'lectura', 'text' => 'Anota la lectura exacta', 'evidence' => 'Foto del medidor'], ['id' => 'limpieza', 'text' => 'Deja limpio']]]]],
        ];
    }

    private function zip(array $def, bool $withMedia = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'kncourse').'.zip';
        $this->zips[] = $path;
        $z = new ZipArchive();
        $z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $z->addFromString('curso/course.json', json_encode($def));
        if ($withMedia) {
            $z->addFromString('curso/media/bienvenida.mp4', str_repeat("\0", 64));
            $z->addFromString('curso/media/sim.html', '<!doctype html><p>sim</p>');
            $z->addFromString('curso/media/paso1.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
        }
        $z->addFromString('curso/../fuera.txt', 'x');
        $z->close();

        return $path;
    }

    private function answerAll(Attempt $a, ?string $wrongId = null): array
    {
        $out = [];
        foreach ($a->questions as $q) {
            $right = array_search(0, $q['order'], true);   // la opción original 0 es la correcta
            $out[$q['id']] = $q['id'] === $wrongId ? ($right + 1) % 4 : $right;
        }

        return $out;
    }

    public function test_import_validates_package_and_versions(): void
    {
        $admin = $this->userWithRoles('superusuario');
        $svc = app(Courses::class);
        try {
            $svc->import($admin, $this->zip($this->definition(), false));
            $this->fail('Debió exigir los medios');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('media/bienvenida.mp4', $e->getMessage());
        }
        $c = $svc->import($admin, $this->zip($this->definition()));
        $this->assertSame(2, count($c->lessons()));
        $this->assertFileExists(Courses::root().'/IND-PRUEBA-1.0/media/sim.html');
        $this->assertFileDoesNotExist(Courses::root().'/fuera.txt');
        $this->assertSame('Dominio', $c->definition['levels'][0]['label']);
        try {
            $svc->import($admin, $this->zip($this->definition()));
            $this->fail('Debió rechazar la misma versión');
        } catch (\InvalidArgumentException) {
        }
        $d = $this->definition();
        $d['version'] = '1.1';
        $c2 = $svc->import($admin, $this->zip($d));
        $this->assertFalse($c->fresh()->is_active);
        $this->assertTrue($c2->is_active);
        $bad = $this->definition();
        $bad['modules'][0]['lessons'][0]['quiz']['questions'][0]['answer'] = 7;
        $bad['code'] = 'OTRO';
        $this->expectException(\InvalidArgumentException::class);
        $svc->import($admin, $this->zip($bad));
    }

    public function test_learner_flow_quiz_automarker_and_final(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        $this->actingAs($hr)->post(route('training.import'), ['file' => new UploadedFile($this->zip($this->definition()), 'curso.zip', 'application/zip', null, true)])->assertSessionHasNoErrors();
        $pos = JobPosition::create(['code' => 'TJR', 'name' => 'Técnico Junior', 'definition' => ['code' => 'TJR', 'name' => 'Técnico Junior']]);
        $d = $this->definition('IND-TJR', 'position', 'TJR');
        app(Courses::class)->import($hr, $this->zip($d));
        $this->assertSame($pos->id, Course::where('code', 'IND-TJR')->value('job_position_id'));

        $emp = Employee::factory()->create(['job_position_id' => $pos->id]);
        $this->actingAs($hr)->post(route('training.assign'), ['employee_id' => $emp->id])->assertSessionHasNoErrors();
        $this->assertSame(2, Enrollment::where('employee_id', $emp->id)->count());
        $e = Enrollment::whereHas('course', fn ($q) => $q->where('code', 'IND-PRUEBA'))->firstOrFail();
        $this->assertSame(['asignado', 0, 'Inicial'], [$e->status, $e->score, $e->level]);

        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => $emp->id])->save();
        $u = $u->fresh();
        $this->actingAs($u)->get(route('training.index'))->assertOk()->assertSee('Curso IND-PRUEBA')->assertSee('Inducción del puesto');
        $this->actingAs($u)->get(route('dashboard'))->assertSee('Mi inducción');
        $this->actingAs($u)->get(route('training.lesson', [$e, 'bienvenida']))->assertOk()->assertSee('<video', false)->assertSee('sandbox="allow-scripts"', false)
            ->assertSee('Paso uno')->assertSee('<strong>equipo</strong>', false)->assertDontSee('<script>alert(1)</script>', false);

        // Medios: solo inscritos o gestión; la simulación va aislada
        $this->actingAs($u)->get(route('training.media', [$e->course, 'media/bienvenida.mp4']))->assertOk();
        $sim = $this->actingAs($u)->get(route('training.media', [$e->course, 'media/sim.html']))->assertOk();
        $this->assertStringContainsString('sandbox allow-scripts', $sim->headers->get('Content-Security-Policy'));
        $other = $this->userWithRoles('tecnico');
        $other->forceFill(['employee_id' => Employee::factory()->create()->id])->save();
        $this->actingAs($other->fresh())->get(route('training.media', [$e->course, 'media/bienvenida.mp4']))->assertForbidden();
        $this->actingAs($other->fresh())->get(route('training.course', $e))->assertForbidden();

        // Terminar la lección lleva al quiz; las respuestas no van en la página
        $this->actingAs($u)->post(route('training.viewed', [$e, 'bienvenida']))->assertRedirect();
        $a = Attempt::where('scope', 'bienvenida')->firstOrFail();
        $this->actingAs($u)->get(route('training.attempt', $a))->assertOk()->assertSee('Pregunta q1')->assertDontSee('Porque q1');
        // Falla la clave: no aprueba
        $this->actingAs($u)->post(route('training.submit', $a), ['answer' => $this->answerAll($a, 'q2')])->assertRedirect();
        $a = $a->fresh();
        $this->assertSame([50, false, true], [$a->score, $a->passed, $a->critical_fail]);
        $this->actingAs($u)->get(route('training.attempt', $a))->assertSee('Porque q2')->assertSee('pregunta clave');
        $this->actingAs($u)->post(route('training.submit', $a), ['answer' => []])->assertStatus(409);
        // Segundo intento correcto
        $this->actingAs($u)->post(route('training.quiz', [$e, 'bienvenida']))->assertRedirect();
        $a2 = Attempt::where('scope', 'bienvenida')->whereNull('submitted_at')->firstOrFail();
        $this->actingAs($u)->post(route('training.submit', $a2), ['answer' => $this->answerAll($a2)]);
        $e = $e->fresh();
        $this->assertSame(100, $e->progress['lessons']['bienvenida']['best']);
        $this->assertSame(2, $e->progress['lessons']['bienvenida']['attempts']);
        // 20 % × 1/2 lecciones + 50 % × 100 = 60 → Intermedio
        $this->assertSame([60, 'Intermedio', 'en_curso'], [$e->score, $e->level, $e->status]);

        // El final exige ver todo
        $this->actingAs($u)->post(route('training.quiz', [$e, 'final']))->assertSessionHasErrors('final');
        $this->actingAs($u)->post(route('training.viewed', [$e, 'normas']))->assertRedirect();
        $this->actingAs($u)->post(route('training.quiz', [$e, 'final']))->assertRedirect();
        $f = Attempt::where('scope', 'final')->firstOrFail();
        $this->assertCount(2, $f->questions);
        $this->actingAs($u)->post(route('training.submit', $f), ['answer' => $this->answerAll($f)]);
        $e = $e->fresh();
        $this->assertSame(['aprobado', 100, 'Dominio'], [$e->status, $e->score, $e->level]);
        $this->assertNotNull($e->completed_at);
        $this->actingAs($u)->get(route('training.course', $e))->assertOk()->assertSee('Dominio · 100/100')->assertSee('Video de la sección · 3:05 min');
        // La oficina lo ve en solo lectura y puede ver la vista previa sin inscribirse
        $this->actingAs($hr)->get(route('training.course', $e))->assertOk()->assertSee('solo lectura');
        $this->actingAs($hr)->get(route('training.preview', [$e->course, 'normas']))->assertOk()->assertSee('Vista previa');
        $this->actingAs($hr)->get(route('training.admin'))->assertOk()->assertSee('Avance del personal')->assertSee('Dominio');
        $this->actingAs($hr)->get(route('training.media', [$e->course, 'media/../../../.env']))->assertNotFound();
    }

    public function test_permissions_and_field_evaluation(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        $c = app(Courses::class)->import($hr, $this->zip($this->definition()));
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('training.admin'))->assertForbidden();
        $sup = $this->userWithRoles('encargado');
        $this->actingAs($sup)->get(route('training.admin'))->assertOk();
        $this->actingAs($sup)->post(route('training.import'), ['file' => new UploadedFile($this->zip($this->definition()), 'c.zip', 'application/zip', null, true)])->assertForbidden();
        $this->actingAs($sup)->get(route('training.field.blank', $c))->assertOk()->assertSee('Usa su EPP completo')->assertSee('Firma del evaluador');

        $emp = Employee::factory()->create();
        $this->actingAs($sup)->post(route('training.field.create'), ['employee_id' => $emp->id, 'course_id' => $c->id])->assertRedirect();
        $ev = FieldEvaluation::firstOrFail();
        $this->actingAs($sup)->post(route('training.field.save', $ev), ['accion' => 'guardar', 'rating' => ['epp' => 'cumple'], 'place' => 'Boca Chica'])->assertSessionHasNoErrors();
        $this->assertSame('draft', $ev->fresh()->status);
        $this->actingAs($sup)->post(route('training.field.save', $ev), ['accion' => 'cerrar', 'rating' => ['epp' => 'cumple']])->assertSessionHasErrors('evaluacion');

        $this->assertSame(['score' => 67, 'decision' => 'no_apto', 'missing' => 0, 'critical' => ['Usa su EPP completo']],
            FieldEvaluations::grade($ev->template, ['epp' => ['rating' => 'no'], 'riesgos' => ['rating' => 'cumple'], 'lectura' => ['rating' => 'cumple'], 'limpieza' => ['rating' => 'na']]));
        $this->assertSame('observaciones', FieldEvaluations::grade($ev->template, ['epp' => ['rating' => 'cumple'], 'riesgos' => ['rating' => 'apoyo'], 'lectura' => ['rating' => 'apoyo'], 'limpieza' => ['rating' => 'cumple']])['decision']);

        $this->actingAs($sup)->post(route('training.field.save', $ev), ['accion' => 'cerrar', 'held_on' => '2026-12-20',
            'rating' => ['epp' => 'cumple', 'riesgos' => 'cumple', 'lectura' => 'apoyo', 'limpieza' => 'cumple'], 'note' => ['lectura' => 'Redondeó una vez'], 'notes' => 'Buen trabajo.'])->assertSessionHasNoErrors();
        $ev = $ev->fresh();
        $this->assertSame(['final', 88, 'apto'], [$ev->status, $ev->score, $ev->decision]);
        $this->actingAs($sup)->post(route('training.field.save', $ev), ['accion' => 'guardar', 'rating' => ['epp' => 'no']])->assertSessionHasErrors('evaluacion');
        $this->assertDatabaseHas('audit_logs', ['action' => 'training.field_evaluation_closed']);
        $this->actingAs($sup)->get(route('people.employees.show', $emp))->assertOk()->assertSee('Evaluación práctica de prueba')->assertSee('Apto · 88 %');
        $this->actingAs($sup)->get(route('training.field.edit', $ev))->assertOk()->assertSee('Redondeó una vez');
        $this->actingAs($this->userWithRoles('tecnico'))->get(route('training.field.edit', $ev))->assertForbidden();
    }
}
