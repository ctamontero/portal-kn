<?php

namespace Tests\Feature;

use App\Domain\Ftth\FtthService;
use App\Domain\Identity\AccessControlException;
use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\FtthPhoto;
use App\Models\FtthProject;
use App\Models\FtthSetting;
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
        $boss = $this->userWithRoles('superusuario');   // 2.53 · documentación de la red: solo superusuarios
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
        $this->actingAs($this->userWithRoles('gerente'))->get(route('ftth.docs.project', $p->id))->assertForbidden();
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
        $svc = app(FtthService::class);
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

    public function test_feeders_set_strands_and_the_map_gets_strands_streets_splices_and_phases(): void
    {
        $boss = $this->userWithRoles('gerente');
        $this->actingAs($boss);
        $base = ['center_lat' => 18.45, 'center_lng' => -69.68, 'zoom' => 15, 'default_service_radius_m' => 150, 'nearby_radius_m' => 500];

        // Ajustes: dos troncales, la segunda de 24 hilos
        $this->get(route('ftth.settings'))->assertOk()->assertSee('Troncales (feeder)')->assertSee('Cantidad de troncales');
        $this->put(route('ftth.settings.update'), $base + ['feeder_count' => 2, 'feeder_name' => [1 => 'Troncal Norte', 2 => ''],
            'feeder_strands' => [1 => 12, 2 => 24]])->assertSessionHasNoErrors();
        $feeders = FtthSetting::current()->feederList();
        $this->assertSame(['Troncal Norte', 'F2'], [$feeders[1]['name'], $feeders[2]['name']]);
        $this->assertSame(24, $feeders[2]['strands']);

        $odf = $this->reg(['type' => 'odf', 'code' => 'ODF-1', 'latitude' => 18.4500, 'longitude' => -69.6800, 'total_ports' => 24])->json('id');
        $mufa = $this->reg(['type' => 'mufa', 'code' => 'MUF-1', 'latitude' => 18.4530, 'longitude' => -69.6800, 'splice_capacity' => 48])->json('id');
        $f1 = FtthElement::findOrFail($this->reg(['type' => 'cable', 'code' => 'TR-01', 'fiber_count' => 12,
            'points' => [[18.4500, -69.6800], [18.4530, -69.6800]]])->assertCreated()->json('id'));
        $d1 = FtthElement::findOrFail($this->reg(['type' => 'cable', 'code' => 'DS-01', 'fiber_count' => 12,
            'points' => [[18.4530, -69.6800], [18.4550, -69.6820]]])->assertCreated()->json('id'));

        // el tramo de nivel troncal toma los hilos de su troncal; la calle sale de la dirección si no se escribe
        $this->put(route('ftth.elements.update', $f1), ['type' => 'cable', 'status' => 'active', 'code' => 'TR-01', 'geometry' => json_encode($f1->geometry),
            'fiber_count' => 12, 'network_level' => 'feeder', 'feeder_no' => 2, 'address' => 'calle duarte, Andrés'])->assertSessionHasNoErrors();
        $f1->refresh();
        $this->assertSame([2, 24, 'Calle Duarte'], [$f1->feeder_no, (int) $f1->fiber_count, $f1->streetName()]);
        $this->assertSame(24, FtthStrand::where('cable_id', $f1->id)->count());
        $this->put(route('ftth.elements.update', $f1), ['type' => 'cable', 'status' => 'active', 'code' => 'TR-01', 'geometry' => json_encode($f1->geometry),
            'fiber_count' => 24, 'network_level' => 'feeder', 'feeder_no' => 7])->assertSessionHasErrors();
        // fuera del nivel troncal no guarda troncal
        $this->put(route('ftth.elements.update', $d1), ['type' => 'cable', 'status' => 'active', 'code' => 'DS-01', 'geometry' => json_encode($d1->geometry),
            'fiber_count' => 12, 'network_level' => 'distribution', 'feeder_no' => 1, 'street' => 'Calle Sánchez'])->assertSessionHasNoErrors();
        $this->assertNull($d1->fresh()->feeder_no);
        $this->assertSame('Calle Sánchez', $d1->fresh()->streetName());

        // empalme en la mufa: troncal hilo 20 → distribución hilo 3
        $this->post(route('ftth.splices.store', $mufa), ['kind' => 'fusion', 'in_cable_id' => $f1->id, 'in_strand' => 20,
            'out_cable_id' => $d1->id, 'out_strand' => 3])->assertSessionHasNoErrors();

        // no se puede quitar la troncal en uso ni dejarla sin el hilo 20
        $this->put(route('ftth.settings.update'), $base + ['feeder_count' => 1, 'feeder_strands' => [1 => 12]])->assertSessionHasErrors('feeder_count');
        $this->put(route('ftth.settings.update'), $base + ['feeder_count' => 2, 'feeder_strands' => [1 => 12, 2 => 12]])->assertSessionHasErrors('feeder_count');
        $this->assertSame(24, (int) $f1->fresh()->fiber_count);
        // sí se puede subirla: el tramo toma los hilos nuevos
        $this->put(route('ftth.settings.update'), $base + ['feeder_count' => 2, 'feeder_strands' => [1 => 12, 2 => 48]])->assertSessionHasNoErrors();
        $this->assertSame(48, (int) $f1->fresh()->fiber_count);
        $this->assertSame(48, FtthStrand::where('cable_id', $f1->id)->count());
        // un formulario sin la sección de troncales no las borra
        $this->put(route('ftth.settings.update'), $base)->assertSessionHasNoErrors();
        $this->assertCount(2, FtthSetting::current()->feederList());

        // datos del mapa: troncales, hilos con estado, empalmes, calles y fases
        $data = $this->getJson(route('ftth.data'))->assertOk()->assertJsonPath('feeders.1.strands', 48)->json();
        $el = collect($data['elements'])->keyBy('id');
        $this->assertSame([2, 48, 'Calle Duarte', 'feeder'], [$el[$f1->id]['f'], $el[$f1->id]['fb'], $el[$f1->id]['st'], $el[$f1->id]['lv']]);
        $this->assertSame([$mufa, $f1->id, 20, $d1->id, 3], array_slice($data['splices'][0], 0, 5));
        $this->assertSame('u', collect($data['strands'][$f1->id])->firstWhere(0, 20)[1]);
        $this->assertArrayHasKey('projects', $data);

        // el mapa trae las vistas y los iconos
        $this->get(route('ftth.map'))->assertOk()->assertSee('Por hilo (troncal y su hilo)')->assertSee('Por splitter')->assertSee('Por fase (despliegue)')
            ->assertSee('ftth-symbols.js');
        $this->get(route('ftth.elements.edit', $f1))->assertOk()->assertSee('Troncal (feeder)')->assertSee('F2 · 48 hilos');
    }

    public function test_naps_and_splitters_get_their_strand_color_and_splice_boxes_derive_strands(): void
    {
        $boss = $this->userWithRoles('gerente');
        $this->actingAs($boss);
        $svc = app(FtthService::class);
        $this->post(route('ftth.projects.store'), ['code' => 'dsp-09', 'name' => 'Expansión Mella', 'zone' => 'Andrés', 'status' => 'building']);
        $project = FtthProject::firstOrFail();
        $pt = fn (string $type, string $code, array $more = []) => $svc->saveElement($boss, ['type' => $type, 'code' => $code, 'status' => 'active',
            'latitude' => 18.45, 'longitude' => -69.68, 'total_ports' => $type === 'nap' ? 8 : null] + $more);

        // despliegue: cada caja toma el primer hilo libre entre sus hermanas, o el que se elija si está libre
        $spl = $pt('splitter', 'SPL-1', ['ftth_project_id' => $project->id]);
        $this->assertSame(1, $spl->strand_no);
        $n1 = $pt('nap', 'NAP-1', ['parent_id' => $spl->id]);
        $n2 = $pt('nap', 'NAP-2', ['parent_id' => $spl->id]);
        $n3 = $pt('nap', 'NAP-3', ['parent_id' => $spl->id, 'strand_no' => 5]);
        $n4 = $pt('nap', 'NAP-4', ['parent_id' => $spl->id]);
        $this->assertSame([1, 2, 5, 3], [$n1->strand_no, $n2->strand_no, $n3->strand_no, $n4->strand_no]);
        $this->assertSame(['Verde', '#2e7d32'], $n4->strandColor());
        try {
            $pt('nap', 'NAP-5', ['parent_id' => $spl->id, 'strand_no' => 2]);
            $this->fail('Hilo repetido');
        } catch (AccessControlException $e) {
            $this->assertStringContainsString('Naranja', $e->getMessage());
            $this->assertStringContainsString('NAP-2', $e->getMessage());
        }
        $this->assertNull($pt('mufa', 'MUF-X')->strand_no);
        // en la ficha se elige a mano; el hilo de una hermana sale ocupado
        $this->get(route('ftth.elements.edit', $n1))->assertOk()->assertSee('Hilo que la alimenta (color)')->assertSee('lo usa NAP-2', false);
        $this->put(route('ftth.elements.update', $n1), ['type' => 'nap', 'status' => 'active', 'code' => 'NAP-1', 'latitude' => 18.45, 'longitude' => -69.68,
            'total_ports' => 8, 'parent_id' => $spl->id, 'strand_no' => 3])->assertSessionHasErrors();
        $this->put(route('ftth.elements.update', $n1), ['type' => 'nap', 'status' => 'active', 'code' => 'NAP-1', 'latitude' => 18.45, 'longitude' => -69.68,
            'total_ports' => 8, 'parent_id' => $spl->id, 'strand_no' => 7])->assertSessionHasNoErrors();
        $this->assertSame(7, $n1->fresh()->strand_no);

        // derivar hilos en la caja de empalme
        $this->reg(['type' => 'odf', 'code' => 'ODF-9', 'latitude' => 18.4600, 'longitude' => -69.6800, 'total_ports' => 24]);
        $mufa = $this->reg(['type' => 'mufa', 'code' => 'MUF-9', 'latitude' => 18.4630, 'longitude' => -69.6800, 'splice_capacity' => 48])->json('id');
        $in = $this->reg(['type' => 'cable', 'code' => 'TR-9', 'fiber_count' => 12, 'points' => [[18.4600, -69.6800], [18.4630, -69.6800]]])->json('id');
        $out = $this->reg(['type' => 'cable', 'code' => 'DS-9', 'fiber_count' => 6, 'points' => [[18.4630, -69.6800], [18.4650, -69.6820]]])->json('id');
        $this->get(route('ftth.elements.show', $mufa))->assertOk()->assertSee('Derivar hilos')->assertSee('Automático (los primeros libres)');

        $this->post(route('ftth.splices.derive', $mufa), ['in_cable_id' => $in, 'out_cable_id' => $out, 'quantity' => 3, 'mode' => 'auto'])
            ->assertSessionHasNoErrors()->assertSessionHas('status', fn ($m) => str_contains($m, '1 (Azul) → 1'));
        $this->post(route('ftth.splices.derive', $mufa), ['in_cable_id' => $in, 'out_cable_id' => $out, 'mode' => 'manual', 'strands' => [8, 6]])
            ->assertSessionHasNoErrors();
        $pairs = FtthSplice::where('ftth_element_id', $mufa)->orderBy('id')->get()->map(fn ($x) => [$x->in_strand, $x->out_strand])->all();
        $this->assertSame([[1, 1], [2, 2], [3, 3], [6, 4], [8, 5]], $pairs);
        $this->assertSame('used', FtthStrand::where('cable_id', $in)->where('number', 8)->value('status'));
        $this->post(route('ftth.splices.derive', $mufa), ['in_cable_id' => $in, 'out_cable_id' => $out, 'mode' => 'manual', 'strands' => [2]])
            ->assertSessionHasErrors('derive');
        $this->post(route('ftth.splices.derive', $mufa), ['in_cable_id' => $in, 'out_cable_id' => $out, 'quantity' => 2, 'mode' => 'auto'])
            ->assertSessionHasErrors('derive');   // al cable que sale solo le queda un hilo
        $this->post(route('ftth.splices.derive', $mufa), ['in_cable_id' => $in, 'out_cable_id' => $out, 'mode' => 'manual'])->assertSessionHasErrors('derive');
        $this->assertSame(5, FtthSplice::where('ftth_element_id', $mufa)->count());

        // el mapa recibe el hilo de cada caja
        $el = collect($this->getJson(route('ftth.data'))->assertOk()->json('elements'))->keyBy('id');
        $this->assertSame([7, 1], [$el[$n1->id]['hn'], $el[$spl->id]['hn']]);
    }

    /** 2.53 · Dashboard: conectar dos elementos con el mouse (fibra en línea recta) y arrastrar un elemento con sus fibras. */
    public function test_connect_two_elements_and_cables_follow_a_moved_element(): void
    {
        $boss = $this->userWithRoles('superusuario');
        $this->actingAs($boss);
        $ce = $this->reg(['type' => 'mufa', 'code' => 'CE-01', 'latitude' => 18.4520, 'longitude' => -69.6000])->json('id');
        $nap = $this->reg(['type' => 'nap', 'code' => 'NAP-9', 'latitude' => 18.4530, 'longitude' => -69.6010])->json('id');
        $this->get(route('ftth.dashboard'))->assertOk()->assertSee(str_replace('/', '\/', route('ftth.register.connect')), false);

        $r = $this->postJson(route('ftth.register.connect'), ['from_id' => $ce, 'to_id' => $nap, 'code' => 'F-77', 'fiber_count' => 12, 'cable_type' => 'adss'])->assertCreated();
        $cable = FtthElement::findOrFail($r->json('id'));
        $this->assertSame(['cable', $ce, $nap, 12], [$cable->type, $cable->from_element_id, $cable->to_element_id, (int) $cable->fiber_count]);
        $this->assertSame([[18.452, -69.6], [18.453, -69.601]], array_map(fn ($p) => [round($p[0], 4), round($p[1], 4)], $cable->geometry));
        $this->postJson(route('ftth.register.connect'), ['from_id' => $nap, 'to_id' => $ce])->assertStatus(422);   // ya conectados
        $this->postJson(route('ftth.register.connect'), ['from_id' => $nap, 'to_id' => $nap])->assertStatus(422);

        // se arrastra la NAP: el extremo de la fibra la sigue y los extremos no cambian
        $this->putJson(route('ftth.register.move', $nap), ['latitude' => 18.4540, 'longitude' => -69.6020])->assertOk();
        $cable->refresh();
        $last = $cable->geometry[count($cable->geometry) - 1];
        $this->assertSame([18.454, -69.602], [round($last[0], 4), round($last[1], 4)]);
        $this->assertSame([$ce, $nap], [$cable->from_element_id, $cable->to_element_id]);

        // propiedades de la fibra desde el clic derecho
        $this->putJson(route('ftth.register.update', $cable->id), ['fiber_count' => 24, 'code' => 'F-78'])->assertOk();
        $this->assertSame(24, (int) $cable->fresh()->fiber_count);
        // la gerencia no entra al dashboard
        $this->actingAs($this->userWithRoles('gerente'))->get(route('ftth.dashboard'))->assertForbidden();
    }
}

