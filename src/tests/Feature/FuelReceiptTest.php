<?php

namespace Tests\Feature;

use App\Integration\Sicf\RequestSigner;
use App\Models\Employee;
use App\Models\FuelLoad;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.12 · Comprobantes de combustible leídos con la IA del SICF; lo no leído queda vacío y editable. */
class FuelReceiptTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    private const OUT = 'clave-saliente-de-prueba-de-al-menos-32-caracteres';

    private const IN = 'clave-entrante-de-prueba-de-al-menos-32-caracteres';

    private User $tech;

    private Vehicle $vehicle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        Storage::fake('local');
        config(['portalkn.sicf.base_url' => 'http://sicf.test', 'portalkn.sicf.outbound_secret' => self::OUT,
            'portalkn.integration_clients' => ['sicf-rd' => self::IN]]);
        $employee = Employee::factory()->create();
        $this->tech = $this->userWithRoles('tecnico');
        $this->tech->forceFill(['employee_id' => $employee->id])->save();
        $this->tech = $this->tech->fresh();
        $this->vehicle = Vehicle::create(['code' => 'V-001', 'kind' => 'moto', 'plate' => 'K012345', 'brand' => 'Honda', 'odometer_km' => 10000,
            'status' => 'active', 'assigned_employee_id' => $employee->id, 'assigned_at' => now()]);
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('recibo.jpg', base64_decode(self::JPEG));
    }

    private function api(): \Closure
    {
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $this->tech->username, 'password' => self::PASSWORD, 'device_name' => 'A15'])
            ->assertCreated()->json('token');

        return fn () => $this->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json']);
    }

    private function sicfReads(): void
    {
        Http::fake(['sicf.test/api/portal/v1/fuel-receipts/read' => Http::response(['success' => true, 'data' => [
            'campos' => ['proveedor_nombre' => 'ESTACION TEXACO ANDRES', 'proveedor_rnc' => '101010101', 'estacion' => null, 'ncf' => 'E310000000123',
                'fecha' => '2026-11-24', 'combustible' => 'Gasolina Regular', 'cantidad' => '3.478', 'precio_unitario' => '287.50', 'itbis' => null,
                'total' => '1000.00', 'forma_pago' => 'Efectivo', 'codigo_seguridad' => 'AB12CD', 'kilometraje' => null],
            'verificaciones' => [['campo' => 'cliente_rnc', 'estado' => 'aviso', 'mensaje' => 'El comprobante no está a nombre de la empresa.']],
            'confianza' => 'media', 'observaciones' => null,
        ]])]);
    }

    public function test_app_reads_the_receipt_through_the_signed_sicf_call(): void
    {
        $this->sicfReads();
        $api = $this->api();
        $api()->post('/api/mobile/v1/vehicle/fuel/read', ['receipt' => $this->photo()])->assertOk()
            ->assertJsonPath('data.campos.ncf', 'E310000000123')->assertJsonPath('data.campos.cantidad', '3.478')
            ->assertJsonPath('data.campos.itbis', null)->assertJsonPath('data.campos.kilometraje', null)
            ->assertJsonPath('data.confianza', 'media')->assertJsonPath('data.verificaciones.0.estado', 'aviso');

        Http::assertSent(function (Request $r) {
            $body = $r->body();
            $expected = RequestSigner::sign(self::OUT, 'POST', '/api/portal/v1/fuel-receipts/read',
                (int) $r->header('X-KN-Timestamp')[0], $r->header('X-KN-Nonce')[0], $body);

            return $r->method() === 'POST' && json_decode($body, true)['archivo_base64'] === self::JPEG
                && $r->header('X-KN-Signature')[0] === $expected && $expected !== RequestSigner::sign(self::OUT, 'POST',
                    '/api/portal/v1/fuel-receipts/read', (int) $r->header('X-KN-Timestamp')[0], $r->header('X-KN-Nonce')[0], '');
        });
        $this->assertSame(0, FuelLoad::count(), 'Leer no registra la carga');
        $this->assertSame([], Storage::disk('local')->allFiles(), 'Leer no guarda la foto');

        // Sin foto, o un archivo que no es imagen
        $api()->postJson('/api/mobile/v1/vehicle/fuel/read', [])->assertUnprocessable();
        $api()->post('/api/mobile/v1/vehicle/fuel/read', ['receipt' => UploadedFile::fake()->createWithContent('a.pdf', '%PDF')])->assertUnprocessable();
    }

    public function test_errors_let_the_technician_continue_by_hand(): void
    {
        $api = $this->api();
        // Un solo simulador del SICF: en Laravel el primer «fake» registrado gana
        $mode = 'off';
        Http::fake(function () use (&$mode) {
            return match ($mode) {
                'off' => Http::response(['success' => false, 'message' => 'La IA está apagada.'], 503),
                'firma' => Http::response(['message' => 'Firma no válida'], 401),
                default => throw new \Illuminate\Http\Client\ConnectionException('sin conexión'),
            };
        });
        $api()->post('/api/mobile/v1/vehicle/fuel/read', ['receipt' => $this->photo()])->assertStatus(503)->assertJsonPath('message', 'La IA está apagada.');

        $mode = 'firma';
        $api()->post('/api/mobile/v1/vehicle/fuel/read', ['receipt' => $this->photo()])->assertStatus(503)
            ->assertJsonPath('message', 'La lectura automática no está disponible; complete los datos a mano.');

        $mode = 'caido';
        $api()->post('/api/mobile/v1/vehicle/fuel/read', ['receipt' => $this->photo()])->assertStatus(503);

        config(['portalkn.sicf.base_url' => null]);
        $api()->post('/api/mobile/v1/vehicle/fuel/read', ['receipt' => $this->photo()])->assertStatus(503);

        // Sin vehículo asignado no hay lectura
        $this->vehicle->forceFill(['assigned_employee_id' => null])->save();
        $api()->post('/api/mobile/v1/vehicle/fuel/read', ['receipt' => $this->photo()])->assertStatus(409);
    }

    public function test_fuel_saves_receipt_fields_and_still_accepts_the_old_form(): void
    {
        $api = $this->api();
        $api()->post('/api/mobile/v1/vehicle/fuel', ['odometer_km' => 10120, 'gallons' => '3.478', 'amount' => '1000', 'payment' => 'efectivo',
            'receipt' => $this->photo(), 'price_per_gallon' => '287.50', 'itbis' => '', 'fuel_type' => 'Gasolina Regular', 'supplier_rnc' => '1-01-01010-1',
            'ncf' => 'e310000000123', 'receipt_date' => '2026-11-24', 'security_code' => 'AB12CD', 'receipt_payment_method' => 'Efectivo', 'ai_confidence' => 'media',
        ])->assertCreated();
        $load = FuelLoad::firstOrFail();
        $this->assertSame('E310000000123', $load->ncf);
        $this->assertSame('101010101', $load->supplier_rnc);
        $this->assertNull($load->itbis);
        $this->assertSame('287.50', (string) $load->price_per_gallon);
        $this->assertSame('media', $load->ai_confidence);

        // Como hasta hoy: sin ninguno de los campos nuevos
        $api()->post('/api/mobile/v1/vehicle/fuel', ['odometer_km' => 10200, 'gallons' => '2', 'amount' => '600', 'receipt' => $this->photo()])->assertCreated();
        $this->assertNull(FuelLoad::latest('id')->first()->ncf);

        // Datos mal escritos sí se rechazan
        $api()->post('/api/mobile/v1/vehicle/fuel', ['odometer_km' => 10300, 'gallons' => '2', 'amount' => '600', 'receipt' => $this->photo(), 'ncf' => 'X123'])
            ->assertUnprocessable()->assertJsonValidationErrors('ncf');
        $api()->post('/api/mobile/v1/vehicle/fuel', ['odometer_km' => 10300, 'gallons' => '2', 'amount' => '600', 'receipt' => $this->photo(), 'receipt_date' => '2099-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('receipt_date');
        $api()->post('/api/mobile/v1/vehicle/fuel', ['odometer_km' => 10300, 'gallons' => '2', 'amount' => '600', 'receipt' => $this->photo(), 'supplier_rnc' => '1234'])
            ->assertUnprocessable()->assertJsonValidationErrors('supplier_rnc');
    }

    public function test_office_completes_the_receipt_before_approving_and_sicf_gets_it(): void
    {
        $this->sicfReads();
        $api = $this->api();
        $api()->post('/api/mobile/v1/vehicle/fuel', ['odometer_km' => 10200, 'gallons' => '2', 'amount' => '600', 'receipt' => $this->photo()])->assertCreated();
        $load = FuelLoad::firstOrFail();
        $manager = $this->userWithRoles('gerente');
        $this->actingAs($manager)->get(route('fleet.expenses'))->assertOk()->assertSee('Sin NCF ni RNC: no da crédito fiscal')->assertSee('Datos del comprobante');

        $this->actingAs($this->userWithRoles('secretaria'))->put(route('fleet.expenses.receipt', $load), ['ncf' => 'B0100000005'])->assertForbidden();
        $this->actingAs($manager)->put(route('fleet.expenses.receipt', $load), ['ncf' => 'B0100000005', 'supplier_rnc' => '101010101',
            'receipt_date' => '2026-11-24', 'itbis' => '91.53'])->assertSessionHasNoErrors();
        $this->assertSame('B0100000005', $load->fresh()->ncf);
        $this->actingAs($manager)->get(route('fleet.expenses'))->assertDontSee('no da crédito fiscal');
        $this->assertDatabaseHas('audit_logs', ['action' => 'fleet.fuel_receipt_updated']);

        // La pantalla web también lee con IA (el técnico en «Mi vehículo», la oficina en el vehículo)
        $this->actingAs($this->tech)->get(route('account.vehicle'))->assertOk()->assertSee('Leer comprobante con IA');
        $this->actingAs($this->tech)->postJson(route('fleet.fuel.read'), ['receipt' => $this->photo()])->assertOk()->assertJsonPath('data.campos.fecha', '2026-11-24');
        $this->actingAs($this->userWithRoles('secretaria'))->postJson(route('fleet.fuel.read'), ['receipt' => $this->photo()])->assertStatus(409);

        $this->actingAs($manager)->put(route('fleet.expenses.review', ['combustible', $load->id]), ['decision' => 'approve'])->assertSessionHasNoErrors();
        $this->actingAs($manager)->put(route('fleet.expenses.receipt', $load), ['ncf' => 'B0100000006'])->assertSessionHasErrors('ncf');

        $raw = '';
        $headers = RequestSigner::headers('sicf-rd', self::IN, 'GET', '/api/v1/fleet-expenses', $raw);
        $this->call('GET', '/api/v1/fleet-expenses', [], [], [], $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json']))
            ->assertOk()->assertJsonPath('data.0.ncf', 'B0100000005')->assertJsonPath('data.0.supplier_rnc', '101010101')
            ->assertJsonPath('data.0.receipt_date', '2026-11-24')->assertJsonPath('data.0.itbis', '91.53')->assertJsonPath('data.0.fuel_type', null);
    }
}
