<?php

namespace Tests\Feature;

use App\Integration\Sicf\RequestSigner;
use App\Models\DailyClosing;
use App\Models\Employee;
use App\Models\FuelLoad;
use App\Models\IncidentReport;
use App\Models\Vehicle;
use App\Models\WorkOrder;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** 2.14 · Cierre diario de caja: borrador, cierre, reapertura del superusuario, reportes y API para el SICF. */
class DailyClosingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
        Carbon::setTestNow('2026-12-02 17:00:00');
        config(['portalkn.integration_clients' => ['sicf-rd' => self::SECRET]]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function signed(string $method, string $uri, array $body = []): TestResponse
    {
        $raw = $body ? json_encode($body) : '';
        $headers = RequestSigner::headers('sicf-rd', self::SECRET, $method, $uri, $raw);

        return $this->call($method, $uri, [], [], [], $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json', 'Content-Type' => 'application/json']), $raw);
    }

    public function test_amounts_typed_with_commas_and_spaces_are_accepted_and_errors_are_in_spanish(): void
    {
        $this->actingAs($this->userWithRoles('secretaria'));
        $this->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '13000', 'transfer_income' => '40, 700',
            'office_expenses' => 'RD$ 2,000.00', 'petty_cash_expenses' => '0.00', 'action' => 'save'])->assertSessionHasNoErrors();
        $c = DailyClosing::firstOrFail();
        $this->assertSame(['40700.00', '2000.00', '53700.00'], [(string) $c->transfer_income, (string) $c->office_expenses, (string) $c->gross_income]);

        $this->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'transfer_income' => 'cuarenta', 'action' => 'save'])
            ->assertSessionHasErrors(['transfer_income' => 'Ingresos por transferencia debe ser un número (por ejemplo 40700 o 40,700.50).']);
    }

    public function test_secretary_saves_and_closes_totals_are_computed_and_only_superuser_reopens(): void
    {
        WorkOrder::factory()->create(['created_at' => '2026-12-02 09:00:00']);
        WorkOrder::factory()->create(['created_at' => '2026-12-02 10:00:00', 'status' => 'completed', 'completed_at' => '2026-12-02 15:00:00']);
        $secretary = $this->userWithRoles('secretaria');
        $tech = $this->userWithRoles('tecnico');
        $this->actingAs($tech)->get(route('cash.closing'))->assertForbidden();

        $this->actingAs($secretary)->get(route('cash.closing'))->assertOk()->assertSee('Terminar y cerrar turno');
        $this->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '1500.50', 'transfer_income' => '2000',
            'office_expenses' => '100', 'petty_cash_expenses' => '250', 'gross_income' => '999999', 'notes' => 'Sin novedad', 'action' => 'save'])->assertSessionHasNoErrors();
        $c = DailyClosing::firstOrFail();
        $this->assertSame('draft', $c->status);
        $this->assertSame('3500.50', (string) $c->gross_income);   // nunca del formulario
        $this->assertSame('3150.50', (string) $c->balance);
        $this->assertSame(1, $c->tickets_opened);
        $this->assertSame(1, $c->tickets_closed);
        $this->assertSame(2, $c->tickets_total);
        $this->assertSame(0, $c->version);

        // el SICF no ve borradores
        $this->signed('GET', '/api/v1/daily-closings')->assertOk()->assertJsonPath('count', 0);

        // 2.19 · cada gasto con monto lleva su justificación para cerrar
        $this->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '1500.50', 'transfer_income' => '2000',
            'office_expenses' => '100', 'petty_cash_expenses' => '250', 'action' => 'close'])->assertSessionHasErrors('closing');
        $this->assertSame('draft', $c->fresh()->status);
        $this->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '1500.50', 'transfer_income' => '2000',
            'office_expenses' => '100', 'office_expenses_note' => 'Agua y café para la oficina, factura 4471',
            'petty_cash_expenses' => '250', 'petty_cash_note' => 'Pasaje de mensajero al banco', 'action' => 'close'])->assertSessionHasNoErrors();
        $this->assertSame('closed', $c->fresh()->status);
        $this->assertSame(1, $c->fresh()->version);
        $this->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '1', 'action' => 'save'])->assertSessionHasErrors('closing');
        $this->post(route('cash.closing.save'), ['report_date' => '2026-12-03', 'cash_income' => '1', 'action' => 'save'])->assertSessionHasErrors('closing');
        // 2.18 · otra persona (no quien cerró) no reabre
        $this->actingAs($this->userWithRoles('secretaria'))->put(route('cash.closing.reopen'), ['report_date' => '2026-12-02', 'reason' => 'Faltó un depósito'])->assertSessionHasErrors('closing');

        // 2.19 · cerrado pero sin aprobar: el SICF aún no lo ve; secretaría no aprueba
        $this->signed('GET', '/api/v1/daily-closings')->assertOk()->assertJsonPath('count', 0);
        $this->actingAs($secretary)->put(route('cash.closing.approve'), ['report_date' => '2026-12-02'])->assertForbidden();
        $encEmp = Employee::factory()->create(['first_name' => 'María', 'last_name' => 'Encarnación Rosario']);
        $encargado = $this->userWithRoles('encargado');
        $encargado->forceFill(['employee_id' => $encEmp->id])->save();
        $this->actingAs($encargado)->get(route('cash.closing'))->assertSee('Cierres por aprobar')->assertSee('Aprobar cierre');
        $this->put(route('cash.closing.approve'), ['report_date' => '2026-12-02', 'note' => 'Cuadra con los depósitos'])->assertSessionHasNoErrors();
        $this->assertSame('approved', $c->fresh()->status);
        $this->assertSame($encargado->id, $c->fresh()->approved_by);
        $this->put(route('cash.closing.approve'), ['report_date' => '2026-12-02'])->assertSessionHasErrors('closing');
        // aprobado: ni quien cerró lo reabre (solo un superusuario)
        $this->actingAs($secretary)->put(route('cash.closing.reopen'), ['report_date' => '2026-12-02', 'reason' => 'Corregir'])->assertSessionHasErrors('closing');

        // SICF: lo toma con todo el detalle y confirma la versión
        $this->signed('GET', '/api/v1/daily-closings')->assertOk()->assertJsonPath('count', 1)->assertJsonPath('data.0.date', '2026-12-02')
            ->assertJsonPath('data.0.version', 1)->assertJsonPath('data.0.cash_income', '1500.50')->assertJsonPath('data.0.sicf_reference', null)
            ->assertJsonPath('data.0.status', 'approved')->assertJsonPath('data.0.approved_by', 'María Encarnación Rosario')
            ->assertJsonPath('data.0.approval_note', 'Cuadra con los depósitos')
            ->assertJsonPath('data.0.office_expenses_note', 'Agua y café para la oficina, factura 4471')
            ->assertJsonPath('data.0.petty_cash_note', 'Pasaje de mensajero al banco')->assertJsonPath('data.0.tickets_total', 2);
        $this->signed('PUT', '/api/v1/daily-closings/2026-12-02/sicf', ['reference' => 'CIERRE-7-v1', 'version' => 1])->assertOk();
        $this->assertTrue($c->fresh()->inSicf());
        $this->getJson('/api/v1/daily-closings')->assertUnauthorized();

        // superusuario reabre; al volver a cerrar sube la versión y, aprobada otra vez, el SICF la vuelve a ver
        $super = $this->userWithRoles('superusuario');
        $this->actingAs($super)->put(route('cash.closing.reopen'), ['report_date' => '2026-12-02', 'reason' => 'Faltó un depósito'])->assertSessionHasNoErrors();
        $this->assertSame('draft', $c->fresh()->status);
        $this->assertNull($c->fresh()->approved_by);
        $this->signed('PUT', '/api/v1/daily-closings/2026-12-02/sicf', ['reference' => 'CIERRE-7-v1', 'version' => 1])->assertNotFound();
        $this->actingAs($secretary)->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '1800', 'transfer_income' => '2000',
            'action' => 'close'])->assertSessionHasNoErrors();
        $this->assertSame(2, $c->fresh()->version);
        $this->assertFalse($c->fresh()->inSicf());
        $this->signed('GET', '/api/v1/daily-closings')->assertJsonPath('count', 0);
        $this->actingAs($this->userWithRoles('gerente'))->put(route('cash.closing.approve'), ['report_date' => '2026-12-02'])->assertSessionHasNoErrors();
        $this->signed('GET', '/api/v1/daily-closings')->assertJsonPath('data.0.version', 2)->assertJsonPath('data.0.sicf_reference', null);
        $this->assertDatabaseHas('audit_logs', ['action' => 'cash.closing_reopened', 'reason' => 'Faltó un depósito']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'cash.closing_approved']);
        $this->assertSame(['approved', 'closed', 'reopened', 'sicf', 'approved', 'closed', 'saved'], $c->events()->pluck('event')->all());
    }

    public function test_approver_name_goes_on_the_signature_and_the_closer_cannot_approve_unless_superuser(): void
    {
        $secEmp = Employee::factory()->create(['first_name' => 'Wendy', 'last_name' => 'Zapata Torres']);
        $secretary = $this->userWithRoles('secretaria');
        $secretary->forceFill(['employee_id' => $secEmp->id])->save();
        $this->actingAs($secretary)->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '500', 'action' => 'close'])->assertSessionHasNoErrors();
        $this->get(route('cash.closing.print', ['fecha' => '2026-12-02']))->assertOk()->assertSee('Wendy Zapata Torres')->assertSee('pendiente de aprobación');

        // un gerente que hizo su propio cuadre no se lo aprueba
        $gerente = $this->userWithRoles('gerente');
        $this->actingAs($gerente)->post(route('cash.closing.save'), ['report_date' => '2026-12-01', 'cash_income' => '300', 'action' => 'close'])->assertSessionHasNoErrors();
        $this->put(route('cash.closing.approve'), ['report_date' => '2026-12-01'])->assertSessionHasErrors('closing');
        $this->get(route('cash.closing', ['fecha' => '2026-12-01']))->assertSee('debe aprobarlo otro gerente');

        // el superusuario sí, y queda anotado
        $supEmp = Employee::factory()->create(['first_name' => 'Iván', 'last_name' => 'Montero']);
        $super = $this->userWithRoles('superusuario');
        $super->forceFill(['employee_id' => $supEmp->id])->save();
        $this->actingAs($super)->post(route('cash.closing.save'), ['report_date' => '2026-11-30', 'cash_income' => '200', 'action' => 'close'])->assertSessionHasNoErrors();
        $this->put(route('cash.closing.approve'), ['report_date' => '2026-11-30'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('audit_logs', ['action' => 'cash.closing_approved', 'reason' => 'Autoaprobación de superusuario']);

        $this->put(route('cash.closing.approve'), ['report_date' => '2026-12-02'])->assertSessionHasNoErrors();
        $this->get(route('cash.closing.print', ['fecha' => '2026-12-02']))->assertSee('Wendy Zapata Torres')->assertSee('Iván Montero')->assertSee('Revisado y aprobado por');
        $pdf = $this->get(route('cash.closing.pdf', ['fecha' => '2026-12-02']))->assertOk()->getContent();
        $this->assertStringContainsString('Zapata Torres', $pdf);
        $this->assertStringContainsString('Aprobado por: Iván Montero', \App\Domain\Cash\DailyClosingService::text(DailyClosing::where('report_date', '2026-12-02')->firstOrFail()));
    }

    public function test_fleet_fuel_and_technician_incidents_join_the_closing_print_email_whatsapp_and_self_reopen(): void
    {
        $f11 = Vehicle::create(['code' => 'KAMSYS-F11', 'kind' => 'carro', 'plate' => 'L111111', 'brand' => 'Toyota', 'odometer_km' => 1000, 'status' => 'active']);
        $f12 = Vehicle::create(['code' => 'KAMSYS-F12', 'kind' => 'carro', 'plate' => 'L222222', 'brand' => 'Toyota', 'odometer_km' => 2000, 'status' => 'active']);
        $emp = Employee::factory()->create(['first_name' => 'Pedro', 'last_name' => 'Técnico']);
        $tech = $this->userWithRoles('tecnico');
        $tech->forceFill(['employee_id' => $emp->id])->save();
        $base = ['user_id' => $tech->id, 'employee_id' => $emp->id, 'station' => 'Shell', 'payment' => 'efectivo'];
        FuelLoad::create($base + ['vehicle_id' => $f11->id, 'loaded_at' => '2026-12-02 08:10:00', 'odometer_km' => 1100, 'gallons' => 5, 'amount' => 1500, 'status' => 'approved']);
        FuelLoad::create($base + ['vehicle_id' => $f12->id, 'loaded_at' => '2026-12-02 11:30:00', 'odometer_km' => 2100, 'gallons' => 3, 'amount' => 900, 'status' => 'pending']);
        FuelLoad::create($base + ['vehicle_id' => $f12->id, 'loaded_at' => '2026-12-02 12:00:00', 'odometer_km' => 2150, 'gallons' => 9, 'amount' => 9999, 'status' => 'rejected']);
        FuelLoad::create($base + ['vehicle_id' => $f11->id, 'loaded_at' => '2026-12-01 09:00:00', 'odometer_km' => 1050, 'gallons' => 2, 'amount' => 700, 'status' => 'approved']);
        IncidentReport::create(['user_id' => $tech->id, 'employee_id' => $emp->id, 'type' => 'averia', 'title' => 'Poste caído en Andrés',
            'description' => 'Cable de alimentación en el suelo', 'occurred_at' => '2026-12-02 10:15:00', 'status' => 'open']);
        IncidentReport::create(['user_id' => $tech->id, 'employee_id' => $emp->id, 'type' => 'personal', 'title' => 'Asunto privado',
            'description' => 'No debe salir', 'occurred_at' => '2026-12-02 10:30:00', 'status' => 'open']);
        IncidentReport::create(['user_id' => $tech->id, 'employee_id' => $emp->id, 'type' => 'accidente', 'title' => 'Choque leve',
            'description' => 'Detalle reservado', 'occurred_at' => '2026-12-02 13:00:00', 'status' => 'open']);

        $secretary = $this->userWithRoles('secretaria');
        $this->actingAs($secretary)->get(route('cash.closing'))->assertOk()->assertSee('KAMSYS-F11')->assertSee('KAMSYS-F12')->assertSee('2,400.00')
            ->assertSee('Poste caído en Andrés')->assertDontSee('Asunto privado')->assertDontSee('Detalle reservado')->assertDontSee('9,999.00');
        $this->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '5000', 'office_expenses' => '100',
            'office_expenses_note' => 'Útiles de oficina', 'notes' => 'Todo en orden en la oficina', 'action' => 'close'])->assertSessionHasNoErrors();
        $c = DailyClosing::firstOrFail();
        $this->assertSame('2400.00', (string) $c->fuel_expenses);
        $this->assertSame('2500.00', (string) $c->total_expenses);
        $this->assertSame('2500.00', (string) $c->balance);
        $this->assertCount(2, $c->fuel_detail);
        // incidentes arriba, una línea, un espacio y luego los comentarios de secretaría
        $this->assertMatchesRegularExpression('/Poste caído en Andrés.*\n.*Accidente reportado.*\n─+\n\nTodo en orden en la oficina$/su', $c->fullNotes());
        $this->assertSame('Todo en orden en la oficina', $c->notes);

        // una carga registrada después del cierre no cambia el turno cerrado
        FuelLoad::create($base + ['vehicle_id' => $f11->id, 'loaded_at' => '2026-12-02 16:00:00', 'odometer_km' => 1200, 'gallons' => 1, 'amount' => 300, 'status' => 'pending']);
        $this->assertSame('2400.00', (string) app(\App\Domain\Cash\DailyClosingService::class)->forDate(Carbon::parse('2026-12-02'))->fuel_expenses);

        // imprimir, WhatsApp y correo
        $this->get(route('cash.closing.print', ['fecha' => '2026-12-02']))->assertOk()->assertSee('Cierre diario de caja')->assertSee('KAMSYS-F12')
            ->assertSee('Poste caído en Andrés')->assertSee('Todo en orden en la oficina')->assertSee('2,500.00');
        $this->get(route('cash.closing', ['fecha' => '2026-12-02']))->assertSee('https://wa.me/?text=', false)->assertSee('Enviar por correo electrónico');
        $wa = \App\Domain\Cash\DailyClosingService::text($c);
        $this->assertStringContainsString("Combustible     RD$ 2,400.00", $wa);
        $this->assertStringContainsString("\n\n*GASTOS*\n```\n", $wa);
        foreach (['Efectivo', 'Transferencia', 'Caja general', 'Caja chica', 'Combustible', 'Balance'] as $label) {   // columnas alineadas a 28
            $this->assertMatchesRegularExpression('/^'.$label.' +RD\$ [\d,.]+$/mu', $wa);
            preg_match('/^'.$label.' +RD\$ [\d,.]+$/mu', $wa, $mm);
            $this->assertSame(28, mb_strlen($mm[0]), $label);
        }
        $this->assertStringContainsString('Poste caído en Andrés', $wa);
        // PDF de una hoja
        $pdf = $this->get(route('cash.closing.pdf', ['fecha' => '2026-12-02']))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(1, preg_match_all('#/Type\s*/Page[^s]#', $pdf));
        $this->get(route('cash.closing.pdf', ['fecha' => '2026-11-30']))->assertNotFound();
        $this->get(route('cash.closing', ['fecha' => '2026-12-02']))->assertSee('Compartir PDF por WhatsApp')->assertDontSee('Enviar resumen y PDF por la API');
        Mail::fake();
        $this->post(route('cash.closing.email'), ['report_date' => '2026-12-02', 'to' => 'no-es-correo'])->assertSessionHasErrors('closing');
        $this->post(route('cash.closing.email'), ['report_date' => '2026-12-02', 'to' => 'gerencia@kamsys.do, contabilidad@kamsys.do'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('daily_closing_events', ['event' => 'emailed', 'details' => 'gerencia@kamsys.do, contabilidad@kamsys.do']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'cash.closing_emailed']);

        // por la API de WhatsApp: primero el resumen, luego el PDF subido a Meta
        $ws = \App\Models\IntegrationSetting::for('whatsapp');
        $ws->fill(['is_enabled' => true, 'config' => ['phone_number_id' => '1234567890', 'graph_version' => 'v23.0']]);
        $ws->secret = 'EAAtoken-de-prueba-de-whatsapp';
        $ws->save();
        \Illuminate\Support\Facades\Http::fake(['graph.facebook.com/*/media' => \Illuminate\Support\Facades\Http::response(['id' => 'MEDIA1']),
            'graph.facebook.com/*/messages' => \Illuminate\Support\Facades\Http::response(['messages' => [['id' => 'wamid.X']]])]);
        $this->get(route('cash.closing', ['fecha' => '2026-12-02']))->assertSee('Enviar resumen y PDF por la API');
        $this->post(route('cash.closing.whatsapp'), ['report_date' => '2026-12-02', 'to' => '809 555 1234'])->assertSessionHasNoErrors();
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_ends_with($r->url(), '/media'));
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_ends_with($r->url(), '/messages') && ($r['type'] ?? null) === 'document'
            && $r['document']['id'] === 'MEDIA1' && $r['to'] === '18095551234');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_ends_with($r->url(), '/messages') && ($r['type'] ?? null) === 'text');
        $this->assertDatabaseHas('daily_closing_events', ['event' => 'whatsapp', 'details' => '+18095551234']);


        // quien cerró reabre el mismo día antes de las 7:00 p. m.; después ya no
        $this->get(route('cash.closing', ['fecha' => '2026-12-02']))->assertSee('hasta las 7:00 p. m.');
        Carbon::setTestNow('2026-12-02 19:05:00');
        $this->get(route('cash.closing', ['fecha' => '2026-12-02']))->assertDontSee('Reabrir turno');
        $this->put(route('cash.closing.reopen'), ['report_date' => '2026-12-02', 'reason' => 'Corregir efectivo'])->assertSessionHasErrors('closing');
        Carbon::setTestNow('2026-12-02 18:30:00');
        $this->put(route('cash.closing.reopen'), ['report_date' => '2026-12-02', 'reason' => 'Corregir efectivo'])->assertSessionHasNoErrors();
        $this->assertSame('draft', $c->fresh()->status);
        // en borrador vuelve a tomar la carga de las 4:00 p. m.
        $this->assertSame('2700.00', (string) app(\App\Domain\Cash\DailyClosingService::class)->forDate(Carbon::parse('2026-12-02'))->fuel_expenses);
        $this->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '5000', 'action' => 'close'])->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-12-03 09:00:00');
        $this->put(route('cash.closing.reopen'), ['report_date' => '2026-12-02', 'reason' => 'Corregir efectivo'])->assertSessionHasErrors('closing');

        // aprobado, el SICF recibe el combustible (con la clave de cada carga), los incidentes y las novedades completas
        $this->actingAs($this->userWithRoles('gerente'))->put(route('cash.closing.approve'), ['report_date' => '2026-12-02'])->assertSessionHasNoErrors();
        $c = $c->fresh();
        $this->signed('GET', '/api/v1/daily-closings')->assertJsonPath('data.0.fuel_expenses', '2700.00')->assertJsonPath('data.0.notes', $c->fullNotes())
            ->assertJsonPath('data.0.fuel_detail.0.key', 'combustible-'.FuelLoad::orderBy('loaded_at')->where('loaded_at', '>=', '2026-12-02')->value('id'))
            ->assertJsonPath('data.0.incidents_detail.0.title', 'Poste caído en Andrés');
    }

    public function test_reviewer_returns_the_closing_closer_justifies_without_changing_amounts_and_resends(): void
    {
        WorkOrder::factory()->create(['created_at' => '2026-11-23 09:48:00', 'client_name' => 'HECTOR JESUS GUANIQUE', 'nic' => '756974', 'domisp_order_id' => 48213,
            'title' => '[PON ROJO] CLIENTE EN LOS ALMA IVET, VERIFICAR EN ALMA IVETT QUE HAY VARIOS CLIENTE EN LOS.',
            'description' => 'CLIENTE EN LOS ALMA IVET, VERIFICAR EN ALMA IVETT QUE HAY VARIOS CLIENTE EN LOS.', 'due_at' => '2026-11-24 09:48:00']);
        WorkOrder::factory()->create(['created_at' => '2026-11-28 09:00:00', 'client_name' => 'Local', 'title' => 'Orden creada en el portal', 'domisp_order_id' => null, 'source' => 'portal']);   // no es de DomISP
        WorkOrder::factory()->create(['created_at' => '2026-12-02 10:00:00', 'status' => 'completed', 'completed_at' => '2026-12-02 15:00:00']);
        $secretary = $this->userWithRoles('secretaria');
        $this->actingAs($secretary)->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '900', 'action' => 'close'])->assertSessionHasNoErrors();
        $c = DailyClosing::firstOrFail();
        // órdenes pendientes acumuladas, fijas al cerrar, debajo de las novedades
        // tickets de DomISP pendientes: número, cliente y trabajo; vencido y sin asignar
        $this->assertCount(1, $c->pending_detail);
        $t = $c->pending_detail[0];
        $this->assertSame('48213', $t['ticket']);
        $this->assertSame('HECTOR JESUS GUANIQUE', $t['client']);
        $this->assertSame('[PON ROJO] CLIENTE EN LOS ALMA IVET, VERIFICAR EN ALMA IVETT QUE HAY VARIOS CLIENTE EN LOS.', $t['work']);
        $this->assertTrue($t['overdue']);
        $this->assertTrue($t['unassigned']);
        $this->get(route('cash.closing.print', ['fecha' => '2026-12-02']))->assertSee('Tickets pendientes en DomISP (1)')->assertSee('#48213')
            ->assertSee('VERIFICAR EN ALMA IVETT')->assertDontSee('Orden creada en el portal');
        $this->get(route('cash.closing', ['fecha' => '2026-12-02']))->assertSee('#48213')->assertSee('Vencida')->assertSee('Sin asignar');
        $this->assertStringContainsString('#48213 · HECTOR JESUS GUANIQUE', \App\Domain\Cash\DailyClosingService::text($c));
        $pdf = $this->get(route('cash.closing.pdf', ['fecha' => '2026-12-02']))->getContent();
        $this->assertStringContainsString('#48213', $pdf);
        $this->assertStringContainsString('VERIFICAR', $pdf);   // el trabajo puede partirse en varias líneas
        // un cierre de antes de 2.20 (sin detalle guardado) muestra los pendientes de ahora
        $old = DailyClosing::create(['report_date' => '2026-11-30', 'status' => 'closed', 'version' => 1, 'cash_income' => 0, 'created_by' => $c->created_by, 'updated_by' => $c->created_by]);
        $this->assertSame('48213', $old->fresh()->pendingList()[0]['ticket']);

        // sin aviso todavía
        $this->get(route('account.payslips'))->assertDontSee('kn-returned');

        // el encargado lo devuelve: motivo obligatorio; secretaría no puede devolver
        $this->put(route('cash.closing.return'), ['report_date' => '2026-12-02', 'reason' => 'Explique el efectivo'])->assertForbidden();
        $encargado = $this->userWithRoles('encargado');
        $this->actingAs($encargado)->put(route('cash.closing.return'), ['report_date' => '2026-12-02', 'reason' => 'corto'])->assertSessionHasErrors('reason');
        $this->put(route('cash.closing.return'), ['report_date' => '2026-12-02', 'reason' => 'El efectivo no cuadra con el depósito de BHD; explique la diferencia.'])->assertSessionHasNoErrors();
        $this->assertSame('returned', $c->fresh()->status);
        $this->put(route('cash.closing.approve'), ['report_date' => '2026-12-02'])->assertSessionHasErrors('closing');   // devuelto: no se aprueba aún
        $this->signed('GET', '/api/v1/daily-closings')->assertJsonPath('count', 0);

        // a quien cuadró le sale la ventana con bandera roja al entrar, y no otra vez antes de 5 minutos
        $this->actingAs($secretary)->get(route('account.payslips'))->assertSee('id="kn-returned"', false)->assertSee('data-show="1"', false)->assertSee('🚩');
        $this->get(route('account.payslips'))->assertSee('data-show="0"', false);
        Carbon::setTestNow('2026-12-02 17:06:00');
        $this->get(route('account.payslips'))->assertSee('data-show="1"', false);
        $this->getJson(route('cash.closing.returned'))->assertJsonPath('count', 1)->assertJsonPath('data.0.label', '02/12/2026');
        $this->actingAs($encargado)->get(route('account.payslips'))->assertDontSee('id="kn-returned"', false);

        // no puede cambiar montos ni reabrir; abre el cierre (queda «visto») y reenvía con la justificación
        $this->actingAs($secretary)->post(route('cash.closing.save'), ['report_date' => '2026-12-02', 'cash_income' => '1200', 'action' => 'close'])->assertSessionHasErrors('closing');
        $this->put(route('cash.closing.reopen'), ['report_date' => '2026-12-02', 'reason' => 'Quiero corregir'])->assertSessionHasErrors('closing');
        $this->get(route('cash.closing', ['fecha' => '2026-12-02']))->assertSee('Reenviar con la justificación');
        $this->assertNotNull($c->fresh()->return_seen_at);
        $this->actingAs($this->userWithRoles('secretaria'))->put(route('cash.closing.resend'), ['report_date' => '2026-12-02', 'response' => 'No soy quien cuadró este turno'])->assertSessionHasErrors('closing');
        $this->actingAs($secretary)->put(route('cash.closing.resend'), ['report_date' => '2026-12-02', 'response' => 'El depósito se hizo el día siguiente; adjunto el volante.'])->assertSessionHasNoErrors();
        $c = $c->fresh();
        $this->assertSame('closed', $c->status);
        $this->assertSame('900.00', (string) $c->cash_income);
        $this->assertSame(1, $c->version);
        $this->getJson(route('cash.closing.returned'))->assertJsonPath('count', 0);
        $this->get(route('account.payslips'))->assertDontSee('id="kn-returned"', false);

        // quien revisa ve la justificación y aprueba
        $this->actingAs($encargado)->get(route('cash.closing', ['fecha' => '2026-12-02']))->assertSee('El depósito se hizo el día siguiente')->assertSee('Aprobar cierre');
        $this->put(route('cash.closing.approve'), ['report_date' => '2026-12-02'])->assertSessionHasNoErrors();
        $this->assertSame(['approved', 'resent', 'returned', 'closed'], $c->events()->pluck('event')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'cash.closing_returned']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'cash.closing_resent']);
    }

    public function test_reports_by_month_and_range(): void
    {
        $manager = $this->userWithRoles('gerente');
        foreach (['2026-12-01' => 1000, '2026-12-02' => 500] as $d => $cash) {
            DailyClosing::create(['report_date' => $d, 'cash_income' => $cash, 'gross_income' => $cash, 'balance' => $cash, 'status' => 'closed', 'version' => 1,
                'created_by' => $manager->id, 'updated_by' => $manager->id, 'closed_by' => $manager->id, 'closed_at' => now()]);
        }
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('cash.closing.report'))->assertForbidden();
        $this->actingAs($manager)->get(route('cash.closing.report', ['mes' => '2026-12']))->assertOk()->assertSee('1,500.00')->assertSee('2 cerrado(s)');
        $this->get(route('cash.closing.report', ['desde' => '2026-12-02', 'hasta' => '2026-12-02']))->assertOk()->assertSee('Cierres del 02/12/2026 al 02/12/2026')->assertDontSee('1,500.00');
        $this->get(route('cash.closing'))->assertOk()->assertSee('Cierre diario');
    }
}
