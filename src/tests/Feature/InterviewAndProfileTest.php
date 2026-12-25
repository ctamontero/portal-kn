<?php

namespace Tests\Feature;

use App\Domain\Recruitment\Bank;
use App\Domain\Recruitment\Grader;
use App\Domain\Recruitment\Instrument;
use App\Domain\Recruitment\Profile;
use App\Models\Employee;
use App\Models\Recruitment\Assessment;
use App\Models\Recruitment\Interview;
use App\Models\Recruitment\TestVersion;
use App\Models\WorkProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2.46 · Sección de estilo (no puntúa), entrevista estructurada y perfil de estilo de trabajo en la ficha. */
class InterviewAndProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    /** La prueba sintética con una sección G de estilo, guía de entrevista y modelo de perfil. */
    private function definition(): array
    {
        $d = json_decode(file_get_contents(base_path('tests/fixtures/recruitment_instrument.json')), true);
        $d['code'] = 'PRUEBA-ESTILO';
        $d['sections'][] = ['id' => 'G', 'name' => 'Estilo de trabajo (no puntúa)'];
        foreach (range(51, 54) as $n) {
            $d['items'][] = ['id' => $n, 'section' => 'G', 'text' => "Estilo $n", 'unscored' => true, 'critical' => false,
                'options' => array_map(fn ($i) => ['key' => 'ABCD'[$i], 'text' => "Frase $i", 'score' => 0, 'style' => 'DISC'[$i]], range(0, 3))];
        }
        $d['interview'] = ['duration_minutes' => 30, 'procedure' => ['Paso uno', 'Paso dos'],
            'competencies' => [['id' => 'servicio', 'name' => 'Atención al cliente', 'weight' => 50, 'questions' => ['¿Cliente molesto?']],
                ['id' => 'integridad', 'name' => 'Integridad', 'weight' => 50, 'critical' => true, 'questions' => ['¿Faltante en caja?']]],
            'practical' => ['Cuadre de caja'], 'style_indicators' => [['text' => 'Escucha con calma', 'style' => 'S'], ['text' => 'Habla con datos', 'style' => 'C'], ['text' => 'Va directo', 'style' => 'D']],
            'decision_rule' => 'Regla', 'section_probes' => ['C' => ['¿Qué controles usa con el dinero?']]];
        $d['profile'] = ['model' => 'DISC', 'evaluation_weight' => 0.5, 'labels' => ['S' => 'Estable · Servicial'],
            'descriptions' => ['S' => ['summary' => 'Paciente y constante.', 'strengths' => 'Escucha.', 'watch' => 'Cambios bruscos.', 'manage' => 'Explique con tiempo.']]];

        return $d;
    }

    private function published(): TestVersion
    {
        $bank = app(Bank::class);
        $admin = $this->userWithRoles('superusuario');
        $v = $bank->importTest($admin, $this->definition());
        $this->assertSame([], $bank->publish($admin, $v));

        return $v->fresh();
    }

    public function test_style_section_does_not_score_and_profile_combines_both_sources(): void
    {
        $v = $this->published();
        $d = $v->definition;
        $this->assertEquals(100, Instrument::totalMax($d));
        $this->assertSame(['G'], Instrument::styleSections($d));
        $this->assertSame('S', collect($d['items'])->firstWhere('id', 51)['options'][2]['style']);
        $this->assertArrayHasKey('interview', $d);

        $answers = ['51' => 'C', '52' => 'C', '53' => 'C', '54' => 'D'];   // S, S, S, C
        $r = Grader::grade($d, $answers);
        $this->assertArrayNotHasKey('G', $r['sections']);
        $this->assertSame(['D' => 0, 'I' => 0, 'S' => 3, 'C' => 1], $r['style']['counts']);
        $this->assertNotContains(51, $r['blanks']);

        $eval = Profile::compute($d, $r['style'], []);
        $this->assertSame(['D' => 0, 'I' => 0, 'S' => 75, 'C' => 25], $eval['scores']);
        $this->assertSame('S', $eval['primary']);
        $both = Profile::compute($d, $r['style'], ['C', 'C']);   // la entrevista ve C
        $this->assertSame(['D' => 0, 'I' => 0, 'S' => 38, 'C' => 63], $both['scores']);
        $this->assertSame('C', $both['primary']);
        $this->assertSame('S', $both['secondary']);
        $this->assertStringContainsString('con rasgos serviciales', $both['label']);
        $this->assertSame('Sin datos suficientes', Profile::compute($d, null, [])['label']);

        // Una pregunta de estilo no puede dar puntos
        $bad = $this->definition();
        $bad['items'][50]['options'][0]['score'] = 1;
        $this->assertNotSame([], Instrument::validate(Bank::normalize($bad)));
    }

    public function test_interview_after_evaluation_saves_profile_into_the_employee_file(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        $v = $this->published();
        $this->actingAs($hr)->post(route('recruitment.store'), ['name' => 'Rosa Candidata', 'position' => 'Secretaria', 'test_version_id' => $v->id])->assertRedirect();
        $a = Assessment::firstOrFail();
        // Responde: la mejor opción en todo menos una crítica en 0; estilo S, S, S, C
        $items = Instrument::itemsById($v->definition);
        $critical = collect($v->definition['items'])->first(fn ($it) => $it['critical'])['id'];
        $answers = ['51' => 'C', '52' => 'C', '53' => 'C', '54' => 'D'];
        foreach ($items as $id => $it) {
            if (empty($it['unscored'])) {
                $answers[(string) $id] = $id === $critical ? collect($it['options'])->firstWhere('score', 0)['key'] : Instrument::bestKey($it);
            }
        }
        $a->forceFill(['status' => 'started', 'started_at' => now(), 'deadline_at' => now()->addMinutes(45), 'answers' => $answers])->save();
        app(\App\Domain\Recruitment\Assessments::class)->submit($a);
        $a->refresh();
        $this->assertContains($critical, $a->result['critical_zero']);

        $this->actingAs($hr)->get(route('recruitment.show', $a))->assertOk()->assertSee('Estilo de trabajo (lo que el candidato dice de sí)')->assertSee('Hacer la entrevista');
        $this->actingAs($hr)->get(route('recruitment.interview', $a))->assertOk()->assertSee('Paso uno')->assertSee('Crítica en 0')->assertSee('Cuadre de caja')
            ->assertSee('Estable · Servicial');

        // Borrador; cerrar sin calificar todo no se permite
        $this->actingAs($hr)->post(route('recruitment.interview.save', $a), ['ratings' => ['servicio' => 4], 'observed' => [0], 'notes' => ['alertas' => 'Explicó su respuesta'], 'accion' => 'guardar'])
            ->assertSessionHasNoErrors();
        $i = Interview::firstOrFail();
        $this->assertSame('draft', $i->status);
        $this->assertEquals(75, $i->score);
        $this->actingAs($hr)->post(route('recruitment.interview.save', $a), ['ratings' => ['servicio' => 4], 'decision' => 'reservas', 'accion' => 'cerrar'])->assertSessionHasErrors('entrevista');
        $this->assertSame(0, WorkProfile::count());

        $this->actingAs($hr)->post(route('recruitment.interview.save', $a), ['ratings' => ['servicio' => 4, 'integridad' => 5], 'observed' => [0, 1], 'decision' => 'recomendado',
            'decision_notes' => 'Buena candidata', 'references_checked' => 1, 'accion' => 'cerrar'])->assertRedirect(route('recruitment.show', $a));
        $i->refresh();
        $this->assertTrue($i->isFinal());
        $this->assertEquals(87.5, $i->score);
        $p = WorkProfile::firstOrFail();
        $this->assertSame('S', $p->primary_style);
        $this->assertSame(['D' => 0, 'I' => 0, 'S' => 63, 'C' => 38], $p->scores);
        $this->assertNull($p->employee_id);
        $this->actingAs($hr)->post(route('recruitment.interview.save', $a), ['ratings' => ['servicio' => 1], 'accion' => 'guardar'])->assertSessionHasErrors('entrevista');

        // Se contrata: se enlaza con su ficha y el perfil aparece allí
        $e = Employee::factory()->create(['first_name' => 'Rosa', 'last_name' => 'Empleada']);
        $this->actingAs($hr)->post(route('recruitment.link', $a), ['employee_id' => $e->id])->assertSessionHasNoErrors();
        $this->assertSame($e->id, $p->fresh()->employee_id);
        $this->actingAs($hr)->get(route('people.employees.show', $e))->assertOk()->assertSee('Selección y estilo de trabajo')->assertSee($p->label)->assertSee('Paciente y constante.')
            ->assertSee('Por verificar');

        // Verificación a los 90 días y seguimiento
        $sup = $this->userWithRoles('encargado');
        $this->actingAs($sup)->post(route('people.employees.profile.verify', [$e, $p]), ['verification' => 'adjusted', 'verification_notes' => 'x'])->assertSessionHasErrors('verified_style');
        $this->actingAs($sup)->post(route('people.employees.profile.verify', [$e, $p]), ['verification' => 'adjusted', 'verified_style' => 'C', 'verification_notes' => 'Muy detallista en los cierres'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['adjusted', 'C'], [$p->fresh()->verification, $p->fresh()->verified_style]);
        $this->actingAs($sup)->post(route('people.employees.profile.note', [$e, $p]), ['body' => 'Mejoró el trato telefónico', 'observed_style' => 'S'])->assertSessionHasNoErrors();
        $this->actingAs($sup)->get(route('people.employees.show', $e))->assertSee('Mejoró el trato telefónico')->assertSee('Ajustado');
        $this->assertDatabaseHas('audit_logs', ['action' => 'people.work_profile_verified']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'recruitment.interview_final']);

        // Quien no tiene el permiso no ve la sección ni puede verificar
        $this->actingAs($this->userWithRoles('tecnico'))->post(route('people.employees.profile.note', [$e, $p]), ['body' => 'x'])->assertForbidden();
    }

    public function test_tests_without_their_own_guide_use_the_generic_interview(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        $bank = app(Bank::class);
        $admin = $this->userWithRoles('superusuario');
        $v = $bank->importTest($admin, json_decode(file_get_contents(base_path('tests/fixtures/recruitment_instrument.json')), true));
        $bank->publish($admin, $v);
        $this->actingAs($hr)->post(route('recruitment.store'), ['name' => 'Juan Técnico', 'test_version_id' => $v->id]);
        $a = Assessment::firstOrFail();
        app(\App\Domain\Recruitment\Assessments::class)->submit($a);
        $this->actingAs($hr)->get(route('recruitment.interview', $a->fresh()))->assertOk()->assertSee('Responsabilidad y confiabilidad')->assertSee('Muchas sin responder');
    }
}
