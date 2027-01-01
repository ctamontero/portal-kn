<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\FtthSurvey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.28 · Mapeo de elementos FTTH (app) y carpeta «Elementos y Recorridos FTTH». */
class FtthSurveyTest extends TestCase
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

    private function payload(array $extra = []): array
    {
        $t = 1764950000000;

        return $extra + [
            'name' => 'Recorrido calle Duarte', 'notes' => 'Postes nuevos frente al colmado',
            'started_at' => $t, 'finished_at' => $t + 600000, 'duration_s' => 600,
            'items' => json_encode([
                ['type' => 'poste', 'code' => 'p-001', 'lat' => 18.4500, 'lng' => -69.6800, 'acc' => 4.6, 't' => $t + 1000],
                ['type' => 'poste', 'code' => 'P-002', 'lat' => 18.4504, 'lng' => -69.6800, 'acc' => 5, 't' => $t + 2000],
                ['type' => 'mufa', 'code' => 'M-001', 'lat' => 18.4505, 'lng' => -69.6801, 'acc' => 5, 't' => $t + 3000],
                ['type' => 'nap', 'code' => 'NAP-001', 'lat' => 18.4508, 'lng' => -69.6800, 'acc' => 6, 't' => $t + 4000],
                ['type' => 'olt', 'lat' => 18.45, 'lng' => -69.68],          // no se mapea en campo: se descarta
                ['type' => 'poste', 'lat' => 'x', 'lng' => -69.68],          // sin coordenadas: se descarta
            ]),
            'track' => json_encode([[18.4500, -69.6800, 5, $t], [18.4504, -69.6800, 5, $t + 1], [18.4508, -69.6800, 6, $t + 2]]),
            'kmz' => UploadedFile::fake()->create('r.kmz', 3, 'application/vnd.google-earth.kmz'),
            'kml' => UploadedFile::fake()->create('r.kml', 2, 'application/vnd.google-earth.kml+xml'),
            'csv' => UploadedFile::fake()->create('r.csv', 1, 'text/csv'),
            'pdf' => UploadedFile::fake()->create('r.pdf', 5, 'application/pdf'),
        ];
    }

    public function test_technician_saves_a_route_with_its_files_and_everyone_with_access_sees_and_downloads_it(): void
    {
        $tech = $this->tech();
        $other = $this->tech();
        $boss = $this->userWithRoles('gerente');

        // el mapeo y la carpeta; nada de dashboard
        $this->actingAs($tech)->get(route('ftth.surveys.mapeo'))->assertOk()->assertSee('Grabar recorrido')->assertSee('Pausar recorrido')
            ->assertSee('Finalizar recorrido')->assertSee('ftth-mapeo.js', false);
        $this->actingAs($this->userWithRoles('asistente'))->get(route('ftth.surveys.mapeo'))->assertForbidden();   // solo ve el mapa

        $r = $this->actingAs($tech)->post(route('ftth.surveys.store'), $this->payload(), ['Accept' => 'application/json'])->assertCreated();
        $s = FtthSurvey::findOrFail($r->json('id'));
        $this->assertSame([$tech->id, 4, 600], [$s->user_id, $s->element_count, $s->duration_s]);
        $this->assertEqualsWithDelta(89, $s->distance_m, 2);
        $this->assertSame(['P-001', 'poste', 5], [$s->items[0]['code'], $s->items[0]['type'], $s->items[0]['acc']]);
        $this->assertSame(['kmz', 'kml', 'csv', 'pdf'], $s->formats());
        foreach (['kmz', 'kml', 'csv', 'pdf'] as $f) {
            Storage::disk('local')->assertExists($s->files[$f]);
            $this->assertStringStartsWith('ftth-recorridos/'.$s->id.'/recorrido-'.$s->id.'-recorrido-calle-duarte.', $s->files[$f]);
        }
        $this->assertStringEndsWith('#r'.$s->id, $r->json('folder'));
        // vacío no se guarda
        $this->post(route('ftth.surveys.store'), ['name' => 'Nada', 'items' => '[]', 'track' => '[]'], ['Accept' => 'application/json'])->assertStatus(422);

        // la carpeta: otro técnico y la gerencia la ven y descargan
        $this->actingAs($other)->get(route('ftth.surveys.index'))->assertOk()->assertSee('Elementos y Recorridos FTTH')->assertSee('Recorrido calle Duarte')
            ->assertSee('2 postes · 1 manga · 1 caja NAP')->assertDontSee('Agregar a la red');
        $this->get(route('ftth.surveys.download', [$s, 'pdf']))->assertOk()->assertDownload('recorrido-'.$s->id.'-recorrido-calle-duarte.pdf');
        $this->getJson(route('ftth.surveys.show', $s))->assertOk()->assertJsonCount(4, 'items')->assertJsonCount(3, 'track');
        // otro técnico no la borra
        $this->delete(route('ftth.surveys.destroy', $s))->assertForbidden();

        // si falta un archivo, KML y CSV se arman en el servidor
        Storage::disk('local')->delete($s->files['kml']);
        $this->get(route('ftth.surveys.download', [$s, 'kml']))->assertOk()->assertSee('<name>NAP-001</name>', false)->assertSee('Recorrido GPS');
        Storage::disk('local')->delete($s->files['pdf']);
        $this->get(route('ftth.surveys.download', [$s, 'pdf']))->assertNotFound();

        // la gerencia lo agrega a la red (una sola vez)
        $this->actingAs($boss)->get(route('ftth.surveys.index'))->assertSee('Agregar a la red');
        $this->post(route('ftth.surveys.import', $s))->assertRedirect()->assertSessionHas('status');
        $this->assertSame(['P-001', 'P-002', 'M-001', 'NAP-001'], FtthElement::orderBy('id')->pluck('code')->all());
        $this->assertSame('gps', FtthElement::where('code', 'NAP-001')->value('captured_with'));
        $this->assertNotNull($s->fresh()->imported_at);
        $this->post(route('ftth.surveys.import', $s))->assertStatus(422);

        // el dueño lo borra con sus archivos
        $this->actingAs($tech)->delete(route('ftth.surveys.destroy', $s))->assertRedirect(route('ftth.surveys.index'));
        $this->assertNull(FtthSurvey::find($s->id));
        Storage::disk('local')->assertMissing($s->files['kmz']);
    }

    public function test_app_menu_flags_and_mapping_link(): void
    {
        $tech = $this->tech();
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->withHeaders($h)->getJson('/api/mobile/v1/me')->assertJsonPath('ftth_network.dashboard', false)->assertJsonPath('ftth_network.surveys', true);
        $url = $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.mapeo'])->assertOk()->json('url');
        $this->withHeaders($h)->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.surveys'])->assertOk();
        $this->flushHeaders();
        $this->get($url)->assertRedirect(route('ftth.surveys.mapeo'));

        // 2.53 · el dashboard en la app: solo superusuarios (la gerencia ve el Mapa FTTH)
        $gte = $this->userWithRoles('gerente');
        $gte->forceFill(['employee_id' => Employee::factory()->create()->id])->save();
        $t1 = $this->postJson('/api/mobile/v1/login', ['username' => $gte->username, 'password' => self::PASSWORD, 'device_name' => 'S23'])->json('token');
        $this->withHeaders(['Authorization' => 'Bearer '.$t1, 'Accept' => 'application/json'])->getJson('/api/mobile/v1/me')
            ->assertJsonPath('ftth_network.dashboard', false)->assertJsonPath('ftth_network.map', true);
        $this->withHeaders(['Authorization' => 'Bearer '.$t1, 'Accept' => 'application/json'])->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.dashboard'])->assertForbidden();
        $boss = $this->userWithRoles('superusuario');
        $boss->forceFill(['employee_id' => Employee::factory()->create()->id])->save();
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $boss->username, 'password' => self::PASSWORD, 'device_name' => 'S24'])->json('token');
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->getJson('/api/mobile/v1/me')
            ->assertJsonPath('ftth_network.dashboard', true)->assertJsonPath('ftth_network.map', true);
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])->postJson('/api/mobile/v1/web-session', ['to' => 'ftth.dashboard'])->assertOk();
    }
}
