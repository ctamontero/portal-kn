<?php

namespace Tests\Feature;

use App\Domain\Ftth\FtthService;
use App\Domain\Ftth\KmlImporter;
use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\FtthImport;
use App\Models\FtthPort;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderType;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.10 · Mapa FTTH: elementos, puertos, factibilidad, importación KML/KMZ y NAP de las órdenes (web y app). */
class FtthTest extends TestCase
{
    use RefreshDatabase;

    private const KML = <<<'KML'
<?xml version="1.0" encoding="UTF-8"?>
<kml xmlns="http://www.opengis.net/kml/2.2">
<Document><name>Red Boca Chica</name>
  <Style id="troncal"><LineStyle><color>ff0000ff</color><width>3</width></LineStyle></Style>
  <Folder><name>NAPs</name>
    <Placemark><name>NAP-01</name><description>Caja 16 puertos, splitter 1x16</description>
      <Point><coordinates>-69.6000000,18.4500000,0</coordinates></Point></Placemark>
  </Folder>
  <Folder><name>Postes</name>
    <Placemark><name>P-100</name><Point><coordinates>-69.6010,18.4510,0</coordinates></Point></Placemark>
  </Folder>
  <Folder><name>Troncal</name>
    <Placemark><name>Fibra principal</name><styleUrl>#troncal</styleUrl>
      <LineString><coordinates>-69.6000,18.4500,0 -69.6000,18.4600,0</coordinates></LineString></Placemark>
  </Folder>
  <Folder><name>Cobertura</name>
    <Placemark><name>Zona centro</name>
      <Polygon><outerBoundaryIs><LinearRing><coordinates>-69.61,18.44,0 -69.59,18.44,0 -69.59,18.46,0 -69.61,18.46,0 -69.61,18.44,0</coordinates></LinearRing></outerBoundaryIs></Polygon></Placemark>
  </Folder>
</Document>
</kml>
KML;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
        Storage::fake('local');
    }

    private function technician(): array
    {
        $employee = Employee::factory()->create();
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $employee->id])->save();

        return [$user->fresh(), $employee];
    }

    private function nap(User $by, string $code, float $lat, float $lng, int $ports = 16, int $reserved = 0, array $extra = []): FtthElement
    {
        return app(FtthService::class)->saveElement($by, ['type' => 'nap', 'code' => $code, 'status' => 'active',
            'latitude' => $lat, 'longitude' => $lng, 'total_ports' => $ports, 'reserved_ports' => $reserved] + $extra);
    }

    public function test_access_by_role_and_map_data(): void
    {
        [$tech] = $this->technician();
        $office = $this->userWithRoles('secretaria');
        $manager = $this->userWithRoles('gerente');

        $this->actingAs($tech)->get(route('ftth.map'))->assertOk();   // 2.28 · el técnico ve el mapa
        $this->actingAs($office)->get(route('ftth.map'))->assertOk()->assertSee('Mapa FTTH')->assertSee('vendor/leaflet/leaflet.js', false);
        $this->actingAs($office)->get(route('ftth.elements.create'))->assertForbidden();
        $this->actingAs($office)->get(route('ftth.settings'))->assertForbidden();
        $this->actingAs($this->userWithRoles('encargado'))->get(route('ftth.settings'))->assertForbidden();

        $this->actingAs($manager)->get(route('ftth.elements.create', ['tipo' => 'nap', 'lat' => 18.45, 'lng' => -69.6]))->assertOk();
        $this->actingAs($manager)->post(route('ftth.elements.store'), [
            'type' => 'nap', 'code' => 'nap-07', 'name' => 'Calle Duarte', 'status' => 'active', 'latitude' => '18.45', 'longitude' => '-69.6',
            'total_ports' => 16, 'reserved_ports' => 2, 'splitter' => '1x16',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $nap = FtthElement::where('code', 'NAP-07')->firstOrFail();
        $this->assertSame([18.45, -69.6], $nap->geometry);
        $this->assertDatabaseHas('audit_logs', ['action' => 'ftth.element_created']);

        // Sin puertos o con más reserva que puertos: se rechaza
        $this->actingAs($manager)->post(route('ftth.elements.store'), ['type' => 'nap', 'status' => 'active', 'latitude' => 18.4, 'longitude' => -69.6, 'total_ports' => 0])
            ->assertSessionHasErrors('type');
        $this->actingAs($manager)->post(route('ftth.elements.store'), ['type' => 'nap', 'status' => 'active', 'latitude' => 18.4, 'longitude' => -69.6, 'total_ports' => 4, 'reserved_ports' => 5])
            ->assertSessionHasErrors('type');
        // Código repetido
        $this->actingAs($manager)->post(route('ftth.elements.store'), ['type' => 'nap', 'code' => 'NAP-07', 'status' => 'active', 'latitude' => 18.4, 'longitude' => -69.6, 'total_ports' => 8])
            ->assertSessionHasErrors('type');
        // Ruta dibujada en el mapa
        $this->actingAs($manager)->post(route('ftth.elements.store'), ['type' => 'cable', 'status' => 'planned', 'name' => 'Ramal 2',
            'geometry' => json_encode([[18.45, -69.6], [18.451, -69.6]])])->assertRedirect()->assertSessionHasNoErrors();
        $cable = FtthElement::where('type', 'cable')->firstOrFail();
        $this->assertGreaterThan(100, $cable->length_m);
        $this->assertLessThan(120, $cable->length_m);
        $this->actingAs($manager)->post(route('ftth.elements.store'), ['type' => 'cable', 'status' => 'active', 'latitude' => 18.4, 'longitude' => -69.6])
            ->assertSessionHasErrors('type');

        $data = $this->actingAs($office)->getJson(route('ftth.data'))->assertOk()->json();
        $row = collect($data['elements'])->firstWhere('id', $nap->id);
        $this->assertSame([0, 16, 2, 'ok'], $row['p']);
        $this->assertSame('NAP-07 · Calle Duarte', $row['n']);
        $this->actingAs($office)->get(route('ftth.elements.index', ['tipo' => 'nap']))->assertOk()->assertSee('NAP-07');
        $this->actingAs($office)->get(route('ftth.elements.show', $nap))->assertOk()->assertSee('Puerto 16');
    }

    public function test_ports_connect_move_release_and_delete_rules(): void
    {
        $manager = $this->userWithRoles('gerente');
        $a = $this->nap($manager, 'NAP-A', 18.45, -69.60, 8);
        $b = $this->nap($manager, 'NAP-B', 18.4505, -69.60, 8);

        $this->actingAs($manager)->post(route('ftth.ports.connect', $a), ['port' => 3, 'nic' => 'NIC100', 'client_name' => 'Ana'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('ftth.ports.connect', $a), ['port' => 3, 'nic' => 'NIC200'])->assertSessionHasErrors('port');
        $this->actingAs($manager)->post(route('ftth.ports.connect', $a), ['port' => 9, 'nic' => 'NIC200'])->assertSessionHasErrors('port');
        $this->assertSame(1, $a->fresh()->usedPorts());

        // El mismo cliente a otra NAP: el puerto anterior se libera solo
        $this->actingAs($manager)->post(route('ftth.ports.connect', $b), ['port' => 1, 'nic' => 'NIC100'])->assertSessionHasNoErrors();
        $this->assertSame(0, $a->fresh()->usedPorts());
        $old = FtthPort::where('ftth_element_id', $a->id)->firstOrFail();
        $this->assertSame('released', $old->status);
        $this->assertNull($old->active_key);
        $this->assertStringContainsString('NAP-B', $old->release_reason);

        // No se puede bajar los puertos por debajo de uno ocupado, ni quitar una NAP con clientes
        $this->actingAs($manager)->post(route('ftth.ports.connect', $b), ['port' => 6, 'nic' => 'NIC300'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->put(route('ftth.elements.update', $b), ['type' => 'nap', 'status' => 'active', 'code' => 'NAP-B', 'total_ports' => 4])
            ->assertSessionHasErrors('type');
        $this->actingAs($manager)->delete(route('ftth.elements.destroy', $b))->assertSessionHasErrors('element');

        $port = FtthPort::active()->where('nic', 'NIC300')->firstOrFail();
        $this->actingAs($manager)->put(route('ftth.ports.release', $port), ['reason' => 'Baja del servicio'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->put(route('ftth.ports.release', $port), ['reason' => 'otra vez'])->assertSessionHasErrors('port');
        $this->actingAs($manager)->post(route('ftth.ports.connect', $b), ['port' => 6, 'nic' => 'NIC400'])->assertSessionHasNoErrors();
        $this->assertSame(2, FtthPort::where('ftth_element_id', $b->id)->where('port', 6)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'ftth.port_released']);

        $this->actingAs($manager)->delete(route('ftth.elements.destroy', $a))->assertRedirect(route('ftth.elements.index'));
        $this->assertModelMissing($a);
    }

    public function test_feasibility_statuses_by_point_coordinates_and_nic(): void
    {
        $manager = $this->userWithRoles('gerente');
        $office = $this->userWithRoles('secretaria');
        $nap = $this->nap($manager, 'NAP-F', 18.45, -69.60, 2);

        $this->actingAs($office)->getJson(route('ftth.feasibility', ['lat' => 18.4509, 'lng' => -69.60]))->assertOk()
            ->assertJsonPath('status', 'available')->assertJsonPath('best.id', $nap->id)->assertJsonPath('naps.0.free_ports', 2)
            ->assertJsonPath('naps.0.within_radius', true);
        $this->actingAs($office)->getJson(route('ftth.feasibility', ['q' => '18.4509, -69.6']))->assertOk()->assertJsonPath('status', 'available');

        // Llena: hay red cerca, pero sin puertos
        $svc = app(FtthService::class);
        $svc->connect($manager, $nap, 1, 'N1', null, null, null, true);
        $svc->connect($manager, $nap, 2, 'N2', null, null, null, true);
        $this->actingAs($office)->getJson(route('ftth.feasibility', ['lat' => 18.4509, 'lng' => -69.60]))->assertJsonPath('status', 'nearby');

        // Dentro de una zona de cobertura
        $svc->saveElement($manager, ['type' => 'cobertura', 'name' => 'Centro', 'status' => 'active',
            'geometry' => json_encode([[[18.44, -69.61], [18.44, -69.59], [18.46, -69.59], [18.46, -69.61]]])]);
        $this->actingAs($office)->getJson(route('ftth.feasibility', ['lat' => 18.4509, 'lng' => -69.60]))
            ->assertJsonPath('status', 'coverage')->assertJsonPath('coverage.0.name', 'Centro');

        // Lejos de todo
        $this->actingAs($office)->getJson(route('ftth.feasibility', ['lat' => 18.60, 'lng' => -69.60]))
            ->assertJsonPath('status', 'outside')->assertJsonPath('naps', []);

        // Por NIC: usa la ubicación de la orden y dice si ya está conectado
        WorkOrder::factory()->create(['nic' => 'NIC777', 'latitude' => 18.4509, 'longitude' => -69.60]);
        $this->actingAs($office)->getJson(route('ftth.feasibility', ['q' => 'NIC777']))->assertOk()->assertJsonPath('client.nic', 'NIC777');
        $this->actingAs($office)->getJson(route('ftth.feasibility', ['q' => 'N1']))->assertOk()->assertJsonPath('client.connection.port', 1);
        $this->actingAs($office)->getJson(route('ftth.feasibility', ['q' => 'NO-EXISTE']))->assertNotFound();
    }

    public function test_kml_import_with_preview_and_idempotent_reimport(): void
    {
        $manager = $this->userWithRoles('gerente');
        $token = $this->upload($manager, 'red.kml', self::KML);
        $this->actingAs($manager)->get(route('ftth.import.preview', $token))->assertOk()
            ->assertSee('NAP-01')->assertSee('Troncal')->assertSee('Cobertura');

        $groups = KmlImporter::groups(app(KmlImporter::class)->load($token)['items']);
        $types = collect($groups)->mapWithKeys(fn ($g) => [$g['key'] => $g['type']])->all();
        $this->assertEqualsCanonicalizing(['nap', 'poste', 'cable', 'cobertura'], array_values($types));

        $this->actingAs($manager)->post(route('ftth.import.confirm', $token), ['layer' => 'Boca Chica', 'types' => $types])
            ->assertRedirect(route('ftth.map'))->assertSessionHasNoErrors();
        $this->assertSame(4, FtthElement::count());
        $nap = FtthElement::where('code', 'NAP-01')->firstOrFail();
        $this->assertSame(16, $nap->total_ports);
        $this->assertSame('1x16', $nap->splitter);
        $this->assertSame([18.45, -69.6], $nap->geometry);
        $this->assertSame('Boca Chica', $nap->layer->name);
        $cable = FtthElement::where('type', 'cable')->firstOrFail();
        $this->assertSame('#ff0000', $cable->color);
        $this->assertGreaterThan(1000, $cable->length_m);
        $this->assertNull(app(KmlImporter::class)->load($token), 'La vista previa se borra al importar');

        // Reimportar igual: nada nuevo
        $token = $this->upload($manager, 'red.kml', self::KML);
        $this->actingAs($manager)->post(route('ftth.import.confirm', $token), ['layer' => 'Boca Chica'])->assertSessionHasNoErrors();
        $this->assertSame(4, FtthElement::count());
        $this->assertSame(4, FtthImport::latest('id')->first()->skipped_count);

        // La NAP se movió en Google Earth: se actualiza por su código, sin duplicarla
        $moved = str_replace('-69.6000000,18.4500000,0', '-69.6002000,18.4501000,0', self::KML);
        $token = $this->upload($manager, 'red.kml', $moved);
        $this->actingAs($manager)->post(route('ftth.import.confirm', $token), ['layer' => 'Boca Chica'])->assertSessionHasNoErrors();
        $this->assertSame(4, FtthElement::count());
        $this->assertSame([18.4501, -69.6002], $nap->fresh()->geometry);
        $this->assertSame(1, FtthImport::latest('id')->first()->updated_count);

        // «No importar» y descartar
        $token = $this->upload($manager, 'otra.kml', str_replace('NAP-01', 'NAP-99', self::KML));
        $skip = collect(KmlImporter::groups(app(KmlImporter::class)->load($token)['items']))->mapWithKeys(fn ($g) => [$g['key'] => 'skip'])->all();
        $this->actingAs($manager)->post(route('ftth.import.confirm', $token), ['types' => $skip])->assertSessionHasNoErrors();
        $this->assertFalse(FtthElement::where('code', 'NAP-99')->exists());
        $token = $this->upload($manager, 'otra.kml', self::KML);
        $this->actingAs($manager)->post(route('ftth.import.confirm', $token), ['discard' => 1])->assertRedirect(route('ftth.settings'));
        $this->assertNull(app(KmlImporter::class)->load($token));

        // Archivos que no son de Google Earth
        $this->actingAs($manager)->post(route('ftth.import.upload'), ['file' => UploadedFile::fake()->createWithContent('red.txt', 'hola')])
            ->assertSessionHasErrors('file');
        $this->actingAs($manager)->post(route('ftth.import.upload'), ['file' => UploadedFile::fake()->createWithContent('mala.kml', '<kml><Document>')])
            ->assertSessionHasErrors('file');
        $this->actingAs($manager)->post(route('ftth.import.upload'), ['file' => UploadedFile::fake()->createWithContent('vacia.kml', '<kml xmlns="http://www.opengis.net/kml/2.2"><Document/></kml>')])
            ->assertSessionHasErrors('file');

        // Capas
        $layer = $nap->layer;
        $this->actingAs($manager)->delete(route('ftth.layers.destroy', $layer), ['with_elements' => 1])->assertSessionHasNoErrors();
        $this->assertSame(0, FtthElement::count());
    }

    public function test_kmz_is_read_when_php_zip_is_available(): void
    {
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('Sin php-zip en este servidor.');
        }
        $manager = $this->userWithRoles('gerente');
        $path = tempnam(sys_get_temp_dir(), 'kmz');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('doc.kml', self::KML);
        $zip->close();
        $token = $this->upload($manager, 'red.kmz', (string) file_get_contents($path));
        @unlink($path);
        $this->assertCount(4, app(KmlImporter::class)->load($token)['items']);
    }

    public function test_technician_connects_the_client_of_an_order_on_web_and_app(): void
    {
        [$tech, $employee] = $this->technician();
        $manager = $this->userWithRoles('gerente');
        $nap = $this->nap($manager, 'NAP-T', 18.45, -69.60, 4, 1);
        $other = $this->nap($manager, 'NAP-U', 18.4502, -69.60, 4);
        $order = WorkOrder::factory()->create([
            'work_order_type_id' => WorkOrderType::where('slug', 'instalacion')->value('id'),
            'assigned_employee_id' => $employee->id, 'assigned_at' => now(), 'status' => 'en_route',
            'latitude' => 18.4503, 'longitude' => -69.60, 'nic' => 'NIC555',
        ]);

        // En camino: ve las NAP cercanas pero aún no puede registrar
        $this->actingAs($tech)->get(route('orders.show', $order))->assertOk()->assertSee('Red FTTH')->assertSee('NAP-T')->assertDontSee('Guardar NAP y puerto');
        $this->actingAs($tech)->put(route('orders.ftth.connect', $order), ['pick' => $nap->id.'-1'])->assertForbidden();

        $order->forceFill(['status' => 'in_progress', 'started_at' => now()])->save();
        $this->actingAs($tech)->get(route('orders.show', $order))->assertOk()->assertSee('Guardar NAP y puerto');
        $this->actingAs($tech)->put(route('orders.ftth.connect', $order), ['pick' => $nap->id.'-2'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ftth_ports', ['ftth_element_id' => $nap->id, 'port' => 2, 'nic' => 'NIC555', 'work_order_id' => $order->id, 'status' => 'active']);
        $this->assertDatabaseHas('work_order_events', ['work_order_id' => $order->id, 'type' => 'ftth_connected']);

        // NAP-T: 4 puertos, 1 de reserva → con 3 ocupados el técnico no puede usar la reserva; la oficina sí
        $svc = app(FtthService::class);
        $svc->connect($manager, $nap, 1, 'X1', null, null, null, true);
        $svc->connect($manager, $nap, 3, 'X3', null, null, null, true);
        $order2 = WorkOrder::factory()->create(['assigned_employee_id' => $employee->id, 'status' => 'in_progress', 'latitude' => 18.45, 'longitude' => -69.6]);
        $this->actingAs($tech)->put(route('orders.ftth.connect', $order2), ['pick' => $nap->id.'-4'])->assertSessionHasErrors('ftth');
        $this->assertStringContainsString('reserva', session('errors')->first('ftth'));
        $this->assertSame([], $svc->freePortNumbers($nap->fresh(), false));
        $this->assertSame([4], $svc->freePortNumbers($nap->fresh(), true));

        // Otro técnico no puede
        [$intruder] = $this->technician();
        $this->actingAs($intruder)->put(route('orders.ftth.connect', $order), ['pick' => $other->id.'-1'])->assertForbidden();

        // App: ver y cambiar la NAP del cliente
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $tech->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])
            ->assertCreated()->assertJsonPath('ftth', true)->json('token');
        $api = fn () => $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
        $api()->getJson("/api/mobile/v1/orders/{$order->id}/ftth")->assertOk()
            ->assertJsonPath('data.connection.port', 2)->assertJsonPath('data.connection.nap.code', 'NAP-T')
            ->assertJsonPath('data.can_connect', true)->assertJsonPath('data.installation', true)
            ->assertJsonPath('data.naps.0.code', 'NAP-U');
        $api()->postJson("/api/mobile/v1/orders/{$order->id}/ftth", ['element_id' => $other->id, 'port' => 4])->assertOk()
            ->assertJsonPath('data.connection.nap.code', 'NAP-U')->assertJsonPath('data.connection.port', 4);
        $this->assertSame(1, FtthPort::active()->where('work_order_id', $order->id)->count());
        $api()->postJson("/api/mobile/v1/orders/{$order->id}/ftth", ['element_id' => $nap->id, 'port' => 1])->assertStatus(409);
        $api()->getJson('/api/mobile/v1/ftth/feasibility?lat=18.45&lng=-69.6')->assertOk();   // 2.28 · el técnico ve el mapa FTTH

        // Cerrada: ya no hay red en la app
        $order->forceFill(['status' => 'completed', 'completed_at' => now()])->save();
        $api()->getJson("/api/mobile/v1/orders/{$order->id}/ftth")->assertNotFound();
        $api()->postJson("/api/mobile/v1/orders/{$order->id}/ftth", ['element_id' => $nap->id, 'port' => 4])->assertStatus(409);

        // La oficina libera desde la orden
        $this->actingAs($manager)->put(route('orders.ftth.release', $order), ['reason' => 'Cambio de equipo'])->assertSessionHasNoErrors();
        $this->assertSame(0, FtthPort::active()->where('work_order_id', $order->id)->count());
    }

    private function upload(User $user, string $name, string $content): string
    {
        $response = $this->actingAs($user)->post(route('ftth.import.upload'), ['file' => UploadedFile::fake()->createWithContent($name, $content)]);
        $response->assertSessionHasNoErrors()->assertRedirect();
        preg_match('#/importar/([0-9a-f-]{36})$#', (string) $response->headers->get('Location'), $m);
        $this->assertNotEmpty($m[1] ?? null, 'Debe ir a la vista previa');

        return $m[1];
    }
}
