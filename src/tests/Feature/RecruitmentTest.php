<?php

namespace Tests\Feature;

use App\Domain\Recruitment\Bank;
use App\Domain\Recruitment\Grader;
use App\Domain\Recruitment\Instrument;
use App\Domain\Recruitment\Shuffler;
use App\Models\Recruitment\Assessment;
use App\Models\Recruitment\Test;
use App\Models\Recruitment\TestVersion;
use Illuminate\Http\UploadedFile;
use App\Domain\Recruitment\Relay;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** 2.45 · Selección de personal: instrumento original, calificación idéntica, orden aleatorio, página del candidato y versiones. */
class RecruitmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
    }

    /** Prueba sintética (las preguntas y la clave reales no están en el código: se importan en el servidor). */
    private function v1(): TestVersion
    {
        $test = Test::where('code', 'PRUEBA-TEST')->first();
        if ($test) {
            return $test->current() ?? $test->versions()->firstOrFail();
        }
        $d = json_decode(file_get_contents(base_path('tests/fixtures/recruitment_instrument.json')), true);
        $bank = app(Bank::class);
        $admin = $this->userWithRoles('superusuario');
        $v = $bank->importTest($admin, $d);
        $this->assertSame([], $bank->publish($admin, $v));

        return $v->fresh();
    }

    public function test_a_test_is_imported_from_its_file_reviewed_and_published(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        $this->actingAs($hr)->get(route('recruitment.bank'))->assertOk()->assertSee('Importar prueba');
        $file = UploadedFile::fake()->createWithContent('prueba.json', file_get_contents(base_path('tests/fixtures/recruitment_instrument.json')));
        $this->actingAs($hr)->post(route('recruitment.bank.import-test'), ['file' => $file])->assertRedirect();
        $v = TestVersion::firstOrFail();
        $this->assertSame('draft', $v->status);
        $this->assertSame('1.0', $v->version);
        $this->actingAs($hr)->get(route('recruitment.index'))->assertSee('No hay evaluaciones publicadas');
        $this->actingAs($hr)->post(route('recruitment.bank.publish', $v))->assertRedirect(route('recruitment.bank'));
        $this->assertSame('published', $v->fresh()->status);
        $this->actingAs($hr)->get(route('recruitment.index'))->assertSee('Prueba sintética para las pruebas automáticas');
        $this->actingAs($hr)->post(route('recruitment.bank.import-test'), ['file' => UploadedFile::fake()->createWithContent('otra.json', '{"nada":1}')])->assertSessionHasErrors('file');
    }

    public function test_original_instrument_is_installed_and_scores_exactly_like_the_previous_reader(): void
    {
        $v = $this->v1();
        $d = $v->definition;
        $this->assertSame('1.0', $v->version);
        $this->assertCount(50, $d['items']);
        $this->assertEquals(100, Instrument::totalMax($d));
        $this->assertEquals(['A' => 16, 'B' => 16, 'C' => 16, 'D' => 16, 'E' => 16, 'F' => 20], Instrument::sectionMax($d));
        $this->assertSame([], Instrument::validate($d));
        $this->assertSame(TestVersion::hash(Bank::normalize($d)), $v->sha256);
                try {
            app(Bank::class)->importTest($this->userWithRoles('superusuario'), ['code' => 'PRUEBA-TEST', 'sections' => [], 'items' => []]);
            $this->fail('No debe importar dos veces la misma prueba.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Ya existe', $e->getMessage());
        }

        // Casos calculados con el lector original (lector_original.py → score)
        $golden = json_decode(file_get_contents(base_path('tests/fixtures/recruitment_golden.json')), true);
        foreach ($golden as $i => $case) {
            $r = Grader::grade($d, $case['answers']);
            $this->assertEqualsWithDelta($case['total'], $r['total'], 0.001, "caso $i: total");
            foreach ($case['sections'] as $s => $score) {
                $this->assertEqualsWithDelta($score, $r['sections'][$s]['score'], 0.001, "caso $i: sección $s");
            }
            $this->assertSame($case['band'], $r['band'], "caso $i: banda");
            $this->assertSame($case['critical_zero'], $r['critical_zero'], "caso $i: críticas");
            $this->assertSame($case['inconsistent'], $r['inconsistent'], "caso $i: inconsistencias");
            $this->assertSame($case['blanks'], $r['blanks'], "caso $i: en blanco");
            $this->assertSame($case['multi'], $r['multi'], "caso $i: múltiples");
            foreach ($case['controls'] as $s => $ok) {
                $this->assertSame($ok, $r['controls'][$s]['ok'], "caso $i: mínimo $s");
            }
        }
    }

    public function test_each_link_gets_its_own_random_order_within_sections(): void
    {
        $d = $this->v1()->definition;
        $a = Shuffler::layout($d);
        $b = Shuffler::layout($d);
        $this->assertCount(50, $a);
        $this->assertEqualsCanonicalizing(range(1, 50), array_column($a, 'id'));
        // Por sección: primero las 8 de A, luego B…, la técnica al final
        $sections = array_map(fn ($r) => collect($d['items'])->firstWhere('id', $r['id'])['section'], $a);
        $this->assertSame(array_merge(...array_map(fn ($s) => array_fill(0, $s === 'F' ? 10 : 8, $s), ['A', 'B', 'C', 'D', 'E', 'F'])), $sections);
        foreach ($a as $row) {
            $this->assertEqualsCanonicalizing(['A', 'B', 'C', 'D', 'E'], $row['opts']);
        }
        $this->assertNotSame(json_encode($a), json_encode($b), 'dos enlaces no salen con el mismo orden');
        $this->assertNotSame(range(1, 50), array_column($a, 'id'));
    }

    public function test_link_candidate_page_answers_and_report(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        $v = $this->v1();
        $this->actingAs($hr)->get(route('recruitment.index'))->assertOk()->assertSee('Nuevo enlace de evaluación');
        $this->actingAs($hr)->post(route('recruitment.store'), ['name' => 'Ana Candidata', 'code' => '012345', 'position' => 'Técnico instalador', 'test_version_id' => $v->id])
            ->assertRedirect(route('recruitment.index'));
        $a = Assessment::firstOrFail();
        $this->assertSame('012345', $a->candidate->code);
        $this->assertSame($v->sha256, $a->version_sha256);
        $this->actingAs($hr)->get(route('recruitment.index'))->assertSee(route('recruitment.take', $a->token));
        auth()->logout();

        // El candidato abre su enlace: no ve puntajes; empieza cuando pulsa «Estoy listo»
        $this->get(route('recruitment.take', $a->token))->assertOk()->assertSee('Estoy listo, iniciar evaluación')->assertDontSee('score');
        $this->assertNull($a->fresh()->started_at);
        $start = $this->postJson(route('recruitment.take.start', $a->token))->assertOk();
        $this->assertStringNotContainsString('score', $start->getContent());
        $this->assertCount(50, $start->json('data.questions'));
        $this->assertSame($a->layout[0]['id'], $start->json('data.questions.0.id'));
        $this->assertEqualsWithDelta(45 * 60, $start->json('seconds_left'), 5);

        // Responde todo con la mejor opción, eligiendo la posición en que la vio
        $items = Instrument::itemsById($v->definition);
        foreach ($a->fresh()->layout as $row) {
            $best = Instrument::bestKey($items[$row['id']]);
            $this->postJson(route('recruitment.take.answer', $a->token), ['id' => $row['id'], 'option' => array_search($best, $row['opts'], true)])->assertOk();
        }
        $this->postJson(route('recruitment.take.event', $a->token), ['type' => 'blur'])->assertOk();
        $this->postJson(route('recruitment.take.answer', $a->token), ['id' => 9999, 'option' => 0])->assertStatus(422);
        $this->postJson(route('recruitment.take.submit', $a->token))->assertOk()->assertJson(['finished' => true]);
        $a->refresh();
        $this->assertSame('submitted', $a->status);
        $this->assertEquals(100, $a->total);
        $this->assertSame([], $a->result['critical_zero']);
        $this->postJson(route('recruitment.take.answer', $a->token), ['id' => 1, 'option' => 0])->assertStatus(409);
        $this->get(route('recruitment.take', $a->token))->assertOk()->assertSee('Evaluación entregada');

        // Informe
        $this->actingAs($hr)->get(route('recruitment.show', $a))->assertOk()->assertSee('Ana Candidata')->assertSee('Alineación laboral alta')
            ->assertSee('Salidas de la página durante la prueba:</b> 1', false)->assertSee($a->version_sha256);
        $this->assertDatabaseHas('audit_logs', ['action' => 'recruitment.assessment_created']);

        // Sin el permiso no se entra
        $this->actingAs($this->userWithRoles('tecnico'))->get(route('recruitment.index'))->assertForbidden();
    }

    public function test_time_runs_out_and_the_evaluation_closes_with_what_was_answered(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        $this->actingAs($hr)->post(route('recruitment.store'), ['name' => 'Luis Candidato', 'test_version_id' => $this->v1()->id]);
        $a = Assessment::firstOrFail();
        $this->assertMatchesRegularExpression('/^\d{6}$/', $a->candidate->code);
        auth()->logout();
        $this->postJson(route('recruitment.take.start', $a->token))->assertOk();
        $row = $a->fresh()->layout[0];
        $this->postJson(route('recruitment.take.answer', $a->token), ['id' => $row['id'], 'option' => 0])->assertOk();

        $this->travel(46)->minutes();
        $this->postJson(route('recruitment.take.answer', $a->token), ['id' => $a->layout[1]['id'], 'option' => 0])->assertStatus(409)->assertJson(['finished' => true]);
        $a->refresh();
        $this->assertSame('expired', $a->status);
        $this->assertNotNull($a->result);
        $this->assertCount(49, $a->result['blanks']);

        // Una anulada no abre
        $this->actingAs($hr)->post(route('recruitment.store'), ['name' => 'Otra', 'test_version_id' => $this->v1()->id]);
        $b = Assessment::latest('id')->first();
        $this->actingAs($hr)->post(route('recruitment.cancel', $b))->assertSessionHasNoErrors();
        auth()->logout();
        $this->get(route('recruitment.take', $b->token))->assertNotFound();
    }

    public function test_versions_change_questions_without_touching_old_results(): void
    {
        $hr = $this->userWithRoles('recursos_humanos');
        $v1 = $this->v1();
        $this->actingAs($hr)->post(route('recruitment.store'), ['name' => 'Antes del cambio', 'test_version_id' => $v1->id]);
        $old = Assessment::firstOrFail();

        $this->actingAs($hr)->post(route('recruitment.bank.draft', $v1->test))->assertRedirect();
        $draft = TestVersion::where('status', 'draft')->firstOrFail();
        $this->assertSame('1.1', $draft->version);
        $this->actingAs($hr)->get(route('recruitment.bank.version', $draft))->assertOk()->assertSee('Publicar versión');

        // Cambiar la pregunta 41: la correcta pasa a ser la C
        $this->actingAs($hr)->post(route('recruitment.bank.item', $draft), ['id' => 41, 'section' => 'F', 'text' => 'Pregunta técnica cambiada',
            'options' => [['text' => 'Uno', 'score' => 0], ['text' => 'Dos', 'score' => 0], ['text' => 'Tres', 'score' => 2], ['text' => '', 'score' => '']]])->assertSessionHasNoErrors();
        $this->assertSame('Pregunta técnica cambiada', collect($draft->fresh()->definition['items'])->firstWhere('id', 41)['text']);
        $this->assertCount(3, collect($draft->fresh()->definition['items'])->firstWhere('id', 41)['options']);
        // Una pregunta nueva y la configuración
        $this->actingAs($hr)->post(route('recruitment.bank.item', $draft), ['section' => 'F', 'text' => 'Pregunta 51', 'critical' => 1,
            'options' => [['text' => 'Sí', 'score' => 2], ['text' => 'No', 'score' => 0]]])->assertSessionHasNoErrors();
        $this->assertSame(51, collect($draft->fresh()->definition['items'])->max('id'));

        // Publicar: la 1.0 queda retirada pero intacta
        $this->actingAs($hr)->post(route('recruitment.bank.publish', $draft), ['notes' => 'Cambio de la 41'])->assertRedirect(route('recruitment.bank'));
        $draft->refresh();
        $this->assertSame('published', $draft->status);
        $this->assertSame('retired', $v1->fresh()->status);
        $this->assertSame($draft->id, $v1->test->current()->id);
        $this->assertEquals(102, Instrument::totalMax($draft->definition));

        // La evaluación vieja se sigue calificando con la 1.0
        $this->assertSame($v1->id, $old->fresh()->test_version_id);
        $this->assertSame('Opción B de la pregunta 41', collect($v1->fresh()->definition['items'])->firstWhere('id', 41)['options'][1]['text']);

        // Una versión publicada no se edita
        $this->actingAs($hr)->post(route('recruitment.bank.item', $draft), ['id' => 1, 'section' => 'A', 'text' => 'x', 'options' => [['text' => 'a', 'score' => 1], ['text' => 'b', 'score' => 0]]])->assertStatus(422);
        $this->expectException(\LogicException::class);
        $v1->fresh()->update(['definition' => ['items' => []]]);
    }

    public function test_public_page_relay_sends_without_scores_and_collects_answers(): void
    {
        $admin = $this->userWithRoles('superusuario');
        $this->actingAs($admin)->get(route('recruitment.relay'))->assertOk()->assertSee('Descargar paquete');
        $this->actingAs($admin)->put(route('recruitment.relay.update'), ['url' => 'http://inseguro.test', 'enabled' => 1])->assertSessionHasErrors('url');
        $this->actingAs($admin)->put(route('recruitment.relay.update'), ['url' => 'https://solucionesliven.com/seleccion/', 'enabled' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(Relay::enabled());
        $secret = Relay::settings()->secret;
        $this->assertGreaterThanOrEqual(64, strlen($secret));

        // El paquete para el hosting trae el relevo y su config.php con la clave
        $zip = $this->actingAs($admin)->get(route('recruitment.relay.package'))->assertOk()->assertHeader('Content-Type', 'application/zip')->getContent();
        $tmp = tempnam(sys_get_temp_dir(), 'z');
        file_put_contents($tmp, $zip);
        $z = new \ZipArchive;
        $z->open($tmp);
        $this->assertNotFalse($z->locateName('seleccion/index.php'));
        $this->assertNotFalse($z->locateName('seleccion/evaluacion.js'));
        $this->assertStringContainsString($secret, (string) $z->getFromName('seleccion/config.php'));
        $this->assertStringContainsString("'/seleccion'", (string) $z->getFromName('seleccion/config.php'));
        $z->close();

        // Enlace nuevo: apunta a la página pública y no se puede abrir en la del portal
        $this->actingAs($admin)->post(route('recruitment.store'), ['name' => 'Remoto', 'test_version_id' => $this->v1()->id]);
        $a = Assessment::latest('id')->firstOrFail();
        $this->assertSame('pending', $a->relay_state);
        $this->assertSame('https://solucionesliven.com/seleccion/candidato/'.$a->token, \App\Http\Controllers\Recruitment\RecruitmentController::linkFor($a));
        $this->get(route('recruitment.take', $a->token))->assertNotFound();

        $layout = $a->layout;
        $pos = array_search('C', $layout[0]['opts'], true);
        $pulls = 0;
        Http::fake(function (HttpRequest $r) use ($a, $layout, $pos, $secret, &$pulls) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            $ts = $r->header('X-KN-Time')[0];
            $this->assertSame(hash_hmac('sha256', $ts."\n".substr($path, strlen('/seleccion'))."\n".$r->body(), $secret), $r->header('X-KN-Sign')[0], 'firma');
            if (str_ends_with($path, '/api/push')) {
                $this->assertStringNotContainsString('score', $r->body(), 'sin puntajes');
                $this->assertSame($a->token, $r['evaluations'][0]['token']);
                $this->assertCount(50, $r['evaluations'][0]['questions']);
                return Http::response(['ok' => true]);
            }
            if (str_ends_with($path, '/api/pull')) {
                $pulls++;
                $t = time();
                return Http::response(['evaluations' => [['token' => $a->token, 'status' => $pulls === 1 ? 'started' : 'submitted', 'started_at' => $t - 600,
                    'deadline_at' => $t + 2100, 'submitted_at' => $pulls === 1 ? null : $t, 'answers' => [(string) $layout[0]['id'] => $pos, (string) $layout[1]['id'] => null],
                    'events' => [['at' => $t - 600, 'type' => 'start'], ['at' => $t - 300, 'type' => 'blur']]]]]);
            }
            return Http::response(['ok' => true]);
        });
        $r = app(Relay::class)->sync();
        $this->assertSame(1, $r['pushed']);
        $a->refresh();
        $this->assertSame('started', $a->status);
        $this->assertSame('relay', $a->channel);
        $this->assertSame('C', $a->answers[(string) $layout[0]['id']]);
        $this->assertSame('', $a->answers[(string) $layout[1]['id']]);

        $r = app(Relay::class)->sync();
        $this->assertSame(1, $r['collected']);
        $a->refresh();
        $this->assertSame('submitted', $a->status);
        $this->assertSame('collected', $a->relay_state);
        $this->assertNotNull($a->result);
        Http::assertSent(fn (HttpRequest $q) => str_ends_with($q->url(), '/api/forget') && $q['tokens'] === [$a->token]);
        $this->actingAs($admin)->get(route('recruitment.show', $a))->assertOk()->assertSee('Salidas de la página durante la prueba:</b> 1', false);
    }
}
