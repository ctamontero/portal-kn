<?php

namespace Tests\Feature;

use App\Domain\Migration\LegacyImporter;
use App\Models\Employee;
use App\Models\FtthElement;
use App\Models\FtthSetting;
use App\Models\FuelLoad;
use App\Models\LibraryDocument;
use App\Models\Vehicle;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** 2.11 · Fase 9: migración del portal anterior (mapa FTTH, vehículos y documentos), idempotente. */
class LegacyMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = ['ftth_kn_elements', 'ftth_map_zones', 'ftth_map_projects', 'ftth_map_settings', 'vehicles',
        'kn241_vehicle_assignments', 'vehicle_fuel_entries', 'kn_documents', 'users'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $default = config('database.default');
        config(['database.connections.legacy' => array_merge(config("database.connections.{$default}"), ['prefix' => 'lm_'])]);
        DB::purge('legacy');
        $this->dropTables();
        $this->createTables();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    private function dropTables(): void
    {
        foreach (self::TABLES as $t) {
            Schema::connection('legacy')->dropIfExists($t);
        }
    }

    private function createTables(): void
    {
        $s = Schema::connection('legacy');
        $s->create('users', fn (Blueprint $t) => $t->id());
        $s->create('ftth_kn_elements', function (Blueprint $t) {
            $t->id();
            foreach (['layer_name', 'source_file', 'source_fingerprint', 'code', 'name', 'asset_type', 'geometry_type', 'style_json', 'notes', 'status'] as $c) {
                $t->string($c)->nullable();
            }
            $t->longText('geometry_json')->nullable();
        });
        $s->create('ftth_map_projects', function (Blueprint $t) {
            $t->id();
            $t->string('name');
        });
        $s->create('ftth_map_zones', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->string('name');
            $t->longText('geometry_json');
            $t->string('color')->nullable();
            $t->string('status')->default('active');
            $t->string('notes')->nullable();
        });
        $s->create('ftth_map_settings', function (Blueprint $t) {
            $t->id();
            $t->string('default_lat');
            $t->string('default_lng');
            $t->string('default_zoom');
        });
        $s->create('vehicles', function (Blueprint $t) {
            $t->id();
            foreach (['code', 'plate', 'make', 'model', 'year', 'description'] as $c) {
                $t->string($c)->nullable();
            }
            $t->unsignedInteger('initial_odometer_km')->default(0);
            $t->boolean('is_active')->default(true);
        });
        $s->create('kn241_vehicle_assignments', function (Blueprint $t) {
            $t->unsignedBigInteger('user_id');
            $t->unsignedBigInteger('vehicle_id');
            $t->dateTime('assigned_at');
        });
        $s->create('vehicle_fuel_entries', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('vehicle_id');
            $t->dateTime('filled_at');
            $t->decimal('gallons', 8, 3);
            $t->decimal('total_cost', 12, 2);
            $t->unsignedInteger('odometer_km')->default(0);
            $t->string('ncf')->nullable();
            $t->string('vendor_name')->nullable();
            $t->dateTime('created_at')->nullable();
        });
        $s->create('kn_documents', function (Blueprint $t) {
            $t->id();
            foreach (['title', 'code', 'category', 'version'] as $c) {
                $t->string($c)->nullable();
            }
            $t->boolean('restricted')->default(false);
            $t->dateTime('deleted_at')->nullable();
        });

        $db = DB::connection('legacy');
        $db->table('users')->insert([['id' => 5], ['id' => 6]]);
        $db->table('ftth_kn_elements')->insert([
            ['layer_name' => 'PON 01 TARJETA 14.kmz / PON 01 / TARJETA 14 / Terminales', 'source_fingerprint' => str_repeat('a', 64), 'name' => "\u{200B}SLA0104",
                'asset_type' => 'other', 'geometry_type' => 'Point', 'geometry_json' => '[18.4452450486304506,-69.6368537649299383,0]', 'style_json' => '{"icon_href":"files/TERMINAL.png"}', 'status' => 'active',
                'source_file' => null, 'code' => null, 'notes' => null],
            ['layer_name' => 'PON 01 TARJETA 14.kmz / PON 01 / TARJETA 14', 'source_fingerprint' => str_repeat('b', 64), 'name' => 'MD/HILOS 03 Y 04',
                'asset_type' => 'other', 'geometry_type' => 'Point', 'geometry_json' => '[18.4428531416,-69.6329711295,0]', 'style_json' => '{}', 'status' => 'active',
                'source_file' => null, 'code' => null, 'notes' => null],
            ['layer_name' => 'PON 01 TARJETA 14.kmz / PON 01 / TARJETA 14', 'source_fingerprint' => str_repeat('c', 64), 'name' => 'FO/12 H01 - 720 mts',
                'asset_type' => 'fiber_cable', 'geometry_type' => 'LineString', 'geometry_json' => '[[18.4453,-69.6362,0],[18.4454,-69.6365,0],[18.4470,-69.6380,0]]',
                'style_json' => '{"line_color":"#0000FF"}', 'status' => 'active', 'source_file' => null, 'code' => null, 'notes' => null],
            ['layer_name' => 'ZONAS DE SERVICIO KN.kmz / ZONAS DE SERVICIO KN', 'source_fingerprint' => str_repeat('d', 64), 'name' => 'ZONA 01 - ANDRES',
                'asset_type' => 'coverage_area', 'geometry_type' => 'Polygon', 'geometry_json' => '[[[18.44,-69.65,0],[18.44,-69.63,0],[18.46,-69.63,0],[18.46,-69.65,0]]]',
                'style_json' => '{}', 'status' => 'active', 'source_file' => null, 'code' => null, 'notes' => null],
            ['layer_name' => 'MALO.kmz', 'source_fingerprint' => str_repeat('e', 64), 'name' => 'Sin coordenadas', 'asset_type' => 'other', 'geometry_type' => 'Point',
                'geometry_json' => '[]', 'style_json' => '{}', 'status' => 'active', 'source_file' => null, 'code' => null, 'notes' => null],
        ]);
        $db->table('ftth_map_projects')->insert(['id' => 1, 'name' => 'RED FTTH KN']);
        $db->table('ftth_map_zones')->insert(['project_id' => 1, 'name' => 'LOS UNIDOS', 'color' => '#deed0c',
            'geometry_json' => '{"type":"Polygon","coordinates":[[[-69.6688,18.4498],[-69.6689,18.4619],[-69.6500,18.4600],[-69.6688,18.4498]]]}']);
        $db->table('ftth_map_settings')->insert(['default_lat' => '18.45', 'default_lng' => '-69.68', 'default_zoom' => '12']);
        $db->table('vehicles')->insert([
            ['id' => 1, 'code' => 'KAMSYS-F11', 'plate' => 'I106853', 'make' => 'HIJET', 'model' => 'CARGO', 'year' => '2016', 'description' => 'HIJET CARGO GRIS', 'initial_odometer_km' => 0, 'is_active' => 1],
            ['id' => 2, 'code' => 'KAMSYS-F12', 'plate' => 'I-106651', 'make' => 'HIJET', 'model' => 'CARGO', 'year' => '2020', 'description' => null, 'initial_odometer_km' => 1000, 'is_active' => 1],
        ]);
        $db->table('kn241_vehicle_assignments')->insert([
            ['user_id' => 5, 'vehicle_id' => 1, 'assigned_at' => '2026-10-18 02:59:31'],
            ['user_id' => 6, 'vehicle_id' => 1, 'assigned_at' => '2026-10-18 03:00:01'],
            ['user_id' => 5, 'vehicle_id' => 2, 'assigned_at' => '2026-10-18 02:59:31'],
        ]);
        $db->table('vehicle_fuel_entries')->insert(['id' => 1, 'vehicle_id' => 2, 'filled_at' => '2026-09-02 20:23:00', 'gallons' => 3.478, 'total_cost' => 1000,
            'odometer_km' => 1500, 'ncf' => 'E310000304034', 'vendor_name' => 'SIGMA PETROLEUM', 'created_at' => '2026-09-02 20:24:01']);
        $db->table('kn_documents')->insert([
            ['title' => 'Reglamento Interno de Trabajo', 'code' => 'RIT-06/2025', 'category' => 'Reglamentos', 'version' => '1', 'restricted' => 0, 'deleted_at' => null],
            ['title' => 'Contrato de Confidencialidad', 'code' => 'CCPD-08/2025', 'category' => 'Contratos individuales', 'version' => '1', 'restricted' => 1, 'deleted_at' => null],
            ['title' => 'Borrado', 'code' => null, 'category' => 'Otros', 'version' => '1', 'restricted' => 0, 'deleted_at' => '2026-10-01 00:00:00'],
        ]);
    }

    public function test_imports_map_vehicles_and_documents_once(): void
    {
        $luis = Employee::factory()->create();
        $ana = Employee::factory()->create();
        $this->userWithRoles('tecnico')->forceFill(['legacy_user_id' => 6, 'employee_id' => $luis->id])->save();
        $this->userWithRoles('tecnico')->forceFill(['legacy_user_id' => 5, 'employee_id' => $ana->id])->save();

        // Prueba: no cambia nada
        $this->artisan('portalkn:import-legacy', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, FtthElement::count());
        $this->assertSame(0, Vehicle::count());

        $this->artisan('portalkn:import-legacy')->expectsOutputToContain('Mapa FTTH: created=5')->assertSuccessful();

        // Mapa: SLA = NAP (sin el espacio invisible), MD = mufa, ruta, zona KN y zona del proyecto; el registro malo se omite
        $nap = FtthElement::where('code', 'SLA0104')->firstOrFail();
        $this->assertSame('nap', $nap->type);
        $this->assertSame([18.445245, -69.6368538], $nap->geometry);
        $this->assertSame('PON 01 TARJETA 14', $nap->layer->name);
        $this->assertSame('mufa', FtthElement::where('name', 'MD/HILOS 03 Y 04')->value('type'));
        $cable = FtthElement::where('type', 'cable')->firstOrFail();
        $this->assertSame('#0000ff', $cable->color);
        $this->assertGreaterThan(200, $cable->length_m);
        $this->assertSame(2, FtthElement::where('type', 'cobertura')->count());
        $zone = FtthElement::where('name', 'LOS UNIDOS')->firstOrFail();
        $this->assertEqualsWithDelta(18.4498, $zone->geometry[0][0][0], 0.0001, 'GeoJSON [lng, lat] pasa a [lat, lng]');
        $this->assertSame('Zonas · RED FTTH KN', $zone->layer->name);
        $this->assertTrue($zone->contains(18.455, -69.665));
        $this->assertSame(-69.68, FtthSetting::current()->center_lng);

        // Vehículos: placa normalizada, última asignación y la carga histórica sin pasar de nuevo al SICF
        $f11 = Vehicle::where('code', 'KAMSYS-F11')->firstOrFail();
        $this->assertSame('camioneta', $f11->kind);
        $this->assertSame($luis->id, $f11->assigned_employee_id, 'La asignación más reciente');
        $f12 = Vehicle::where('plate', 'I106651')->firstOrFail();
        $this->assertSame($ana->id, $f12->assigned_employee_id);
        $this->assertSame(1500, $f12->odometer_km);
        $fuel = FuelLoad::firstOrFail();
        $this->assertSame('approved', $fuel->status);
        $this->assertSame('PORTAL-ANTERIOR', $fuel->sicf_reference);

        // Documentos: quedan «falta el archivo»; el confidencial, solo para gerencia
        $this->assertSame(2, LibraryDocument::count());
        $ccpd = LibraryDocument::where('code', 'CCPD-08/2025')->firstOrFail();
        $this->assertSame('missing_file', $ccpd->status);
        $this->assertSame(['superusuario', 'gerente'], $ccpd->roles);

        // Otra vez: nada nuevo
        $this->artisan('portalkn:import-legacy')->assertSuccessful();
        $this->assertSame(5, FtthElement::count());
        $this->assertSame(2, Vehicle::count());
        $this->assertSame(1, FuelLoad::count());
        $this->assertSame(2, LibraryDocument::count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'legacy.imported']);
    }

    public function test_screen_is_for_superusers_and_runs_one_module(): void
    {
        $this->actingAs($this->userWithRoles('gerente'))->get(route('migration.index'))->assertForbidden();
        $admin = $this->userWithRoles('superusuario');
        $this->actingAs($admin)->get(route('migration.index'))->assertOk()->assertSee('Mapa FTTH')->assertSee('Nómina, volantes');
        $this->actingAs($admin)->post(route('migration.run'), ['module' => 'ftth', 'dry_run' => 1])->assertSessionHas('status');
        $this->assertSame(0, FtthElement::count());
        $this->actingAs($admin)->post(route('migration.run'), ['module' => 'ftth'])->assertSessionHas('status');
        $this->assertSame(5, FtthElement::count());
        $this->assertSame(0, Vehicle::count());
        $this->actingAs($admin)->post(route('migration.run'), ['module' => 'nomina'])->assertSessionHasErrors('module');
        $this->assertSame(2, \App\Models\LegacyImportRun::count());
        $this->assertSame([], array_diff(array_keys(LegacyImporter::MODULES), ['ftth', 'vehicles', 'documents', 'closings']));
    }
}
