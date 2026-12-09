<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\FtthPhoto;
use App\Models\FtthProject;
use App\Models\FtthSplice;
use App\Models\FtthStrand;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.25 · Registro y documentación de la red FTTH (editor web/app, postes, hilos, empalmes, fotos, despliegues, diagrama). */
class FtthNetworkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
    }

    private function tech(): User
    {
        $u = $this->userWithRoles('tecnico');
        $u->forceFill(['employee_id' => Employee::factory()->create()->id])->save();

        return $u->fresh();
    }

    private function reg(array $body)
    {
        return $this->postJson(route('ftth.register.store'), $body);
    }

    public function test_units_are_registered_with_gps_or_a_click_inside_a_deployment(): void
    {
        $boss = $this->userWithRoles('gerente');
        $tech = $this->tech();
        $clerk = $this->userWithRoles('asistente');

        $this->actingAs($boss)->post(route('ftth.projects.store'), ['code' => 'dsp-01', 'name' => 'Expansión Duarte', 'zone' => 'Andrés', 'status' => 'building'])
            ->assertRedirect();
        $project = FtthProject::where('code', 'DSP-01')->firstOrFail();

        // el técnico registra (sin poder editar ni borrar); quien solo ve, no
        $this->actingAs($clerk)->get(route('ftth.register'))->assertForbidden();
        $this->actingAs($tech)->get(route('ftth.register'))->assertOk()->assertSee('Registrar en la red')->assertSee('Expansión Duarte');
        $this->getJson(route('ftth.register.data'))->assertOk()->assertJsonStructure(['elements', 'types']);
        $this->get(route('ftth.elements.create'))->assertForbidden();

        $nap = $this->reg(['type' => 'nap', 'project_id' => $project->id, 'code' => 'nap-101', 'latitude' => 18.4501, 'longitude' => -69.6801,
            'accuracy' => 6.4, 'captured_with' => 'gps', 'mounting' => 'poste', 'splitter' => '1x16'])
            ->assertCreated()->assertJsonPath('label', 'NAP-101')->json();
        $e = FtthElement::findOrFail($nap['id']);
        $this->assertSame([$project->id, 'gps', 6, 16, 'poste'], [$e->ftth_project_id, $e->captured_with, $e->gps_accuracy_m, $e->total_ports, $e->mounting]);
        $this->reg(['type' => 'nap', 'latitude' => 18.4502, 'longitude' => -69.6802, 'code' => 'NAP-101'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'NAP-101'));
        $this->reg(['type' => 'mufa'])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'ubicación'));
        $this->reg(['type' => 'cobertura', 'latitude' => 18.45, 'longitude' => -69.68])->assertStatus(422);

        // foto desde el editor (con la posición)
        $this->post(route('ftth.photos.store', $e), ['photo' => UploadedFile::fake()->image('nap.jpg', 800, 600), 'latitude' => 18.4501, 'longitude' => -69.6801],
            ['Accept' => 'application/json'])->assertCreated();
        $photo = FtthPhoto::firstOrFail();
        Storage::disk('local')->assertExists($photo->path);
        $this->actingAs($clerk)->get(route('ftth.photos.show', $photo))->assertOk();
        $this->actingAs($tech)->delete(route('ftth.photos.destroy', $photo))->assertForbidden();
        $this->actingAs($boss)->delete(route('ftth.photos.destroy', $photo))->assertRedirect();
        Storage::disk('local')->assertMissing($photo->path);

        // la app ve qué puede hacer
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])->json('token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token])->getJson('/api/mobile/v1/me')
            ->assertJsonPath('ftth_network.register', false)->assertJsonPath('ftth_network.dashboard', false)->assertJsonPath('ftth_network.view', false)
            ->assertJsonPath('ftth', true)->assertJsonPath('ftth_network.map', true)->assertJsonPath('ftth_network.survey', true);
    }

    public function test_fiber_route_snaps_to_poles_finds_its_ends_and_gets_colored_strands(): void
    {
        $boss = $this->userWithRoles('gerente');
        $this->actingAs($boss);
        $odf = $this->reg(['type' => 'odf', 'code' => 'ODF-1', 'latitude' => 18.4500, 'longitude' => -69.6800, 'total_ports' => 24])->json('id');
        $p1 = $this->reg(['type' => 'poste', 'code' => 'P-1', 'latitude' => 18.4510, 'longitude' => -69.6800])->json('id');
        $p2 = $this->reg(['type' => 'poste', 'code' => 'P-2', 'latitude' => 18.4520, 'longitude' => -69.6800])->json('id');
        $mufa = $this->reg(['type' => 'mufa', 'code' => 'MUF-1', 'latitude' => 18.4530, 'longitude' => -69.6800, 'splice_capacity' => 48])->json('id');

        // puntos tocados cerca (≈5 m) de los postes: se enganchan; el último cae cerca de la mufa
        $res = $this->reg(['type' => 'cable', 'code' => 'F-001', 'cable_type' => 'adss', 'fiber_count' => 24, 'slack_m' => 30, 'snap' => true,
            'points' => [[18.45001, -69.68001], [18.45104, -69.68002], [18.45203, -69.67998], [18.45299, -69.68001]]])
            ->assertCreated()->assertJsonPath('poles', 2)->assertJsonPath('from', 'ODF-1')->assertJsonPath('to', 'MUF-1')->json();
        $cable = FtthElement::findOrFail($res['id']);
        $this->assertSame([$p1, $p2], $cable->poles);
        $this->assertSame([18.451, -69.68], $cable->geometry[1]);
        $this->assertSame([$odf, $mufa, $odf], [$cable->from_element_id, $cable->to_element_id, $cable->parent_id]);
        $this->assertEqualsWithDelta(333, $cable->length_m, 5);
        $this->assertSame(24, FtthStrand::where('cable_id', $cable->id)->count());
        $h13 = FtthStrand::where('cable_id', $cable->id)->where('number', 13)->firstOrFail();
        $this->assertSame([2, 'Azul', 'Naranja'], [$h13->tube, $h13->colorName(), $h13->tubeColorName()]);

        // sin enganchar y creando postes donde no hay
        $res2 = $this->reg(['type' => 'cable', 'code' => 'F-002', 'fiber_count' => 12, 'snap' => true, 'create_poles' => true,
            'points' => [[18.45299, -69.68001], [18.4540, -69.6810], [18.4550, -69.6820]]])->assertCreated()->json();
        $this->assertSame(2, $res2['poles']);
        $this->assertSame(4, FtthElement::where('type', 'poste')->count());
        $this->reg(['type' => 'cable', 'fiber_count' => 12, 'points' => [[18.45, -69.68]]])->assertStatus(422);
        $this->reg(['type' => 'cable', 'points' => [[18.45, -69.68], [18.46, -69.68]]])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'hilos'));

        // la ficha del cable muestra sus postes y los hilos con colores
        $this->get(route('ftth.elements.show', $cable))->assertOk()->assertSee('Postes de la ruta · 2')->assertSee('Hilos · 24')->assertSee('Aguamarina')
            ->assertSee('ODF-1')->assertSee('MUF-1');

        // un hilo se reserva a mano
        $this->put(route('ftth.strands.update', $h13), ['status' => 'reserved', 'destination' => 'Cliente corporativo'])->assertRedirect();
        $this->assertSame('reserved', $h13->fresh()->status);

        // empalme en la mufa: F-001 hilo 1 → F-002 hilo 1
        $f2 = $res2['id'];
        $this->post(route('ftth.splices.store', $mufa), ['kind' => 'fusion', 'tray' => 1, 'in_cable_id' => $cable->id, 'in_strand' => 1,
            'out_cable_id' => $f2, 'out_strand' => 1, 'loss_db' => '0.04'])->assertSessionHasNoErrors();
        $this->post(route('ftth.splices.store', $mufa), ['kind' => 'fusion', 'in_cable_id' => $cable->id, 'in_strand' => 30])->assertSessionHasErrors('splice');
        $this->post(route('ftth.splices.store', $p1), ['kind' => 'fusion', 'in_cable_id' => $cable->id, 'in_strand' => 2])->assertSessionHasErrors('splice');
        $s1 = FtthStrand::where('cable_id', $cable->id)->where('number', 1)->firstOrFail();
        $this->assertSame('used', $s1->status);
        $this->assertStringContainsString('MUF-1', $s1->destination);
        $this->assertSame(1, FtthElement::find($mufa)->splices_used);
        $this->get(route('ftth.elements.show', $mufa))->assertOk()->assertSee('Empalmes · 1')->assertSee('0.04 dB')->assertSee('F-001');
        $this->delete(route('ftth.splices.destroy', FtthSplice::firstOrFail()))->assertRedirect();
        $this->assertSame('free', $s1->fresh()->status);
        $this->assertSame(0, FtthElement::find($mufa)->splices_used);

        // al bajar los hilos del cable en el formulario, se quitan los libres que sobran (el reservado se queda)
        $this->put(route('ftth.elements.update', $cable), ['type' => 'cable', 'status' => 'active', 'code' => 'F-001', 'geometry' => json_encode($cable->geometry),
            'fiber_count' => 12])->assertSessionHasNoErrors();
        $this->assertSame(13, FtthStrand::where('cable_id', $cable->id)->count());
    }

    public function test_documentation_summary_materials_map_and_diagram(): void
    {
        $boss = $this->userWithRoles('gerente');
        $this->actingAs($boss);
        $this->post(route('ftth.projects.store'), ['name' => 'Boca Chica Norte', 'status' => 'building']);
        $p = FtthProject::firstOrFail();
        $base = ['project_id' => $p->id];
        $this->reg($base + ['type' => 'central', 'code' => 'CEN-1', 'latitude' => 18.45, 'longitude' => -69.60]);
        $this->reg($base + ['type' => 'nap', 'code' => 'NAP-1', 'latitude' => 18.452, 'longitude' => -69.60, 'brand' => 'Furukawa', 'model' => 'NAP16']);
        $this->reg($base + ['type' => 'nap', 'code' => 'NAP-2', 'latitude' => 18.454, 'longitude' => -69.60, 'brand' => 'Furukawa', 'model' => 'NAP16']);
        $this->reg($base + ['type' => 'cable', 'code' => 'F-10', 'cable_type' => 'adss', 'fiber_count' => 12, 'slack_m' => 20,
            'points' => [[18.45, -69.60], [18.452, -69.60]]])->assertCreated();
        $loose = $this->reg(['type' => 'poste', 'code' => 'P-SUELTO', 'latitude' => 18.46, 'longitude' => -69.61])->json('id');

        $this->get(route('ftth.docs.manage'))->assertOk()->assertSee('Documentación de la red')->assertSee('Boca Chica Norte')->assertSee('1 elemento(s) de la red no están');
        $this->get(route('ftth.docs.project', $p->id))->assertOk()
            ->assertSee('Materiales')->assertSee('Caja NAP')->assertSee('Furukawa NAP16')->assertSee('Cable de fibra ADSS')
            ->assertSee('<svg', false)->assertSee('CEN-1')->assertSee('F-10 · 12h')->assertSee('doc-map', false)
            ->assertDontSee('P-SUELTO');
        $svg = $this->get(route('ftth.docs.diagram', $p->id))->assertOk()->assertHeader('Content-Type', 'image/svg+xml')->getContent();
        $this->assertStringContainsString('NAP-1', $svg);

        // toda la red: se pasa el poste suelto al despliegue
        $this->get(route('ftth.docs.project', 'red'))->assertOk()->assertSee('P-SUELTO');
        $this->put(route('ftth.projects.assign', $p), ['elements' => [$loose]])->assertRedirect();
        $this->assertSame($p->id, FtthElement::find($loose)->ftth_project_id);
        $this->put(route('ftth.projects.update', $p), ['name' => 'Boca Chica Norte', 'status' => 'done', 'started_on' => '2026-12-01', 'finished_on' => '2026-11-01'])
            ->assertSessionHasErrors('finished_on');

        // 2.28 · la documentación es solo de la gerencia
        $this->actingAs($this->tech())->get(route('ftth.docs.manage'))->assertForbidden();
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('ftth.docs.project', $p->id))->assertForbidden();
    }

    public function test_app_opens_portal_pages_with_a_one_time_link(): void
    {
        $tech = $this->tech();
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $url = $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.map'])->assertOk()->json('url');
        // 2.28 · el técnico no abre el dashboard ni el registro de la red
        $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.docs'])->assertForbidden();
        $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.register'])->assertForbidden();
        $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.dashboard'])->assertForbidden();

        $this->flushHeaders();
        $this->get($url)->assertRedirect(route('ftth.map'))->assertCookie('kn_app');
        $this->assertAuthenticatedAs($tech);
        // dentro de la app: sin el menú del portal, y con el mapeo y la carpeta a mano
        $this->get(route('ftth.map'))->assertOk()->assertSee('class="in-app"', false)
            ->assertSee('Mapeo de elementos FTTH')->assertSee('Elementos y Recorridos FTTH');
        // el enlace sirve una sola vez, y alterado no sirve
        auth()->logout();
        $this->get($url)->assertForbidden();
        $this->get(str_replace('ftth.map', 'ftth.docs', $url))->assertForbidden();
    }

    /** 2.26 · Caja de herramientas: popup de datos, mover, eliminar (el técnico solo lo suyo) y modo grabar (lote). */
    public function test_toolbox_edits_moves_and_deletes_with_ownership_and_batch_from_recording(): void
    {
        $boss = $this->userWithRoles('gerente');
        $tech = $this->tech();
        $other = $this->tech();

        $this->actingAs($tech);
        $pole = $this->reg(['type' => 'poste', 'code' => 'p-1', 'latitude' => 18.4510, 'longitude' => -69.6800])->assertCreated()
            ->assertJsonPath('element.cb', $tech->id)->json('id');
        $pole2 = $this->reg(['type' => 'poste', 'code' => 'p-2', 'latitude' => 18.4520, 'longitude' => -69.6800])->json('id');
        // la fibra se engancha al poste más cercano con la distancia elegida (2–5 m): a ~3,3 m con 2 m no, con 4 m sí
        $far = $this->reg(['type' => 'cable', 'fiber_count' => 12, 'points' => [[18.45103, -69.6800], [18.4520, -69.6800]], 'snap' => true, 'snap_m' => 2])
            ->assertCreated()->json('id');
        $this->assertSame([$pole2], FtthElement::find($far)->poles);
        $cable = $this->reg(['type' => 'cable', 'fiber_count' => 12, 'points' => [[18.45103, -69.6800], [18.4520, -69.6800]], 'snap' => true, 'snap_m' => 4])
            ->assertCreated()->json('id');
        $this->assertSame([$pole, $pole2], FtthElement::find($cable)->poles);

        // popup: datos y propiedades
        $this->getJson(route('ftth.register.element', $pole))->assertOk()->assertJsonPath('can_edit', true)->assertJsonPath('fields.code', 'P-1');
        $this->putJson(route('ftth.register.update', $pole), ['code' => 'p-1a', 'name' => 'Esquina Duarte', 'mounting' => 'poste', 'brand' => 'Postes RD'])
            ->assertOk()->assertJsonPath('element.cd', 'P-1A');
        $p = FtthElement::find($pole);
        $this->assertSame(['P-1A', 'Esquina Duarte', 'Postes RD'], [$p->code, $p->name, $p->brand]);
        $this->putJson(route('ftth.register.update', $cable), ['fiber_count' => 24, 'name' => 'Troncal'])->assertOk();
        $this->assertSame(24, FtthStrand::where('cable_id', $cable)->count());

        // mover el poste arrastra la fibra que pasa por él
        $this->putJson(route('ftth.register.move', $pole), ['latitude' => 18.4511, 'longitude' => -69.6801])->assertOk();
        $this->assertEqualsWithDelta(18.4511, FtthElement::find($cable)->geometry[0][0], 1e-6);
        $this->putJson(route('ftth.register.move', $cable), ['points' => [[18.4511, -69.6801], [18.4515, -69.6805], [18.4520, -69.6800]]])->assertOk();
        $this->assertCount(3, FtthElement::find($cable)->geometry);

        // otro técnico ve, pero no cambia ni borra lo ajeno
        $this->actingAs($other);
        $this->getJson(route('ftth.register.element', $pole))->assertOk()->assertJsonPath('can_edit', false);
        $this->putJson(route('ftth.register.update', $pole), ['name' => 'x'])->assertStatus(422);
        $this->putJson(route('ftth.register.move', $pole), ['latitude' => 18.46, 'longitude' => -69.69])->assertStatus(422);
        $this->deleteJson(route('ftth.register.destroy', $pole))->assertStatus(422);
        $this->assertNotNull(FtthElement::find($pole));

        // la gerencia sí; el dueño también
        $this->actingAs($boss)->deleteJson(route('ftth.register.destroy', $far))->assertOk();
        $this->actingAs($tech)->deleteJson(route('ftth.register.destroy', $cable))->assertOk();
        $this->assertNull(FtthElement::find($cable));
        $this->assertSame(0, FtthStrand::where('cable_id', $cable)->count());

        // modo grabar: postes con autonumeración y la fibra por ellos, todo o nada
        $items = [
            ['type' => 'poste', 'code' => 'R-001', 'latitude' => 18.4600, 'longitude' => -69.6900, 'accuracy' => 5, 'captured_with' => 'gps'],
            ['type' => 'poste', 'code' => 'R-002', 'latitude' => 18.4605, 'longitude' => -69.6900, 'accuracy' => 4, 'captured_with' => 'gps'],
            ['type' => 'cable', 'code' => 'F-R1', 'fiber_count' => 12, 'points' => [[18.4600, -69.6900], [18.4605, -69.6900]], 'snap' => true, 'snap_m' => 5, 'captured_with' => 'gps'],
        ];
        $this->postJson(route('ftth.register.batch'), ['items' => $items])->assertCreated()->assertJsonCount(3, 'elements');
        $f = FtthElement::where('code', 'F-R1')->firstOrFail();
        $this->assertCount(2, $f->poles);
        $this->assertSame('gps', $f->captured_with);
        $items[0]['code'] = 'R-009';
        $items[2]['code'] = 'F-R2';
        $this->postJson(route('ftth.register.batch'), ['items' => $items])->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'R-002'));
        $this->assertNull(FtthElement::where('code', 'R-009')->first());
    }

    /** 2.31 · Botón «Ubicación» del lanzador Kamsys MDM: el Mapa FTTH abre en el punto con las NAP a 300 m. */
    public function test_map_opens_at_the_sent_location_with_naps_within_300_m(): void
    {
        $tech = $this->tech();
        $gerente = $this->userWithRoles('gerente');
        $svc = app(\App\Domain\Ftth\FtthService::class);
        $near = $svc->saveElement($gerente, ['type' => 'nap', 'code' => 'NAP-CERCA', 'status' => 'active', 'latitude' => 18.4500, 'longitude' => -69.6000, 'total_ports' => 8, 'reserved_ports' => 0]);
        $mid = $svc->saveElement($gerente, ['type' => 'nap', 'code' => 'NAP-MEDIA', 'status' => 'active', 'latitude' => 18.4520, 'longitude' => -69.6000, 'total_ports' => 4, 'reserved_ports' => 0]);
        $svc->saveElement($gerente, ['type' => 'nap', 'code' => 'NAP-LEJOS', 'status' => 'active', 'latitude' => 18.4550, 'longitude' => -69.6000, 'total_ports' => 16, 'reserved_ports' => 0]);
        $svc->connect($gerente, $mid, 1, 'N9', null, null, null, true);

        // La app pide el enlace con el punto: la sesión web abre el mapa ahí.
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $url = $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.map', 'lat' => 18.45, 'lng' => -69.6])->assertOk()->json('url');
        $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.map', 'lat' => 95, 'lng' => -69.6])->assertStatus(422);
        $this->flushHeaders();
        $this->get($url)->assertRedirect(route('ftth.map', ['cerca' => '18.45,-69.6', 'radio' => 300]));
        $this->get(route('ftth.map', ['cerca' => '18.45,-69.6']))->assertOk()->assertSee('Cajas NAP a 300 m')->assertSee('"near":{"lat":18.45', false);
        $this->get(route('ftth.map', ['cerca' => 'no es un punto']))->assertOk()->assertDontSee('Cajas NAP a 300 m');

        // Las NAP a 300 m, por cercanía, con distancia y puertos libres.
        $this->getJson(route('ftth.near', ['lat' => 18.45, 'lng' => -69.6]))->assertOk()
            ->assertJsonPath('radius_m', 300)->assertJsonCount(2, 'naps')
            ->assertJsonPath('naps.0.id', $near->id)->assertJsonPath('naps.0.free_ports', 8)
            ->assertJsonPath('naps.1.id', $mid->id)->assertJsonPath('naps.1.free_ports', 3)->assertJsonPath('free_total', 11);
        $this->getJson(route('ftth.near', ['lat' => 18.45, 'lng' => -69.6, 'radio' => 1000]))->assertJsonCount(3, 'naps');
        auth()->logout();
        $this->getJson(route('ftth.near', ['lat' => 18.45, 'lng' => -69.6]))->assertUnauthorized();
    }

}
