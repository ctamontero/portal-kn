<?php

namespace Tests\Feature;

use App\Domain\Orders\ServiceDocuments;
use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\WorkOrder;
use App\Models\WorkOrderDocument;
use App\Models\WorkOrderType;
use Database\Seeders\WorkOrderTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** 2.52 · Contrato de servicio en las instalaciones, hoja de servicio técnico en los soportes, y datos de la empresa. */
class ServiceDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        $this->seed(WorkOrderTypeSeeder::class);
    }

    private function technician(): array
    {
        $employee = Employee::factory()->create();
        $user = $this->userWithRoles('tecnico');
        $user->forceFill(['employee_id' => $employee->id])->save();

        return [$user->fresh(), $employee];
    }

    private function company(): void
    {
        $admin = $this->userWithRoles('superusuario');
        $this->actingAs($admin)->put(route('admin.settings.company.update'), ['legal_name' => 'Soluciones Liven, S.R.L.', 'brand' => 'Kamsys Network',
            'rnc' => '1-32-00000-1', 'address' => 'Andrés, Boca Chica', 'city' => 'Andrés', 'representative' => 'Iván Montero', 'representative_title' => 'Gerente',
            'phone' => '809-000-0000', 'whatsapp' => '809-000-0001', 'email' => 'servicio@kamsys.net', 'support_hours' => 'L-S 8 a 6',
            'install_meters' => 150, 'install_cost' => 1500, 'reconnection_fee' => 300, 'temp_suspension_fee' => 300, 'deposit' => 0,
            'suspend_after_days' => 5, 'terminate_after_months' => 3, 'default_billing_day' => 1,
            'plans' => "Fibra Hogar 100 | 100 | 50 | 1800\nFibra Hogar 200 | 200 | 100 | 2,500"])->assertSessionHasNoErrors();
    }

    public function test_billing_periods(): void
    {
        $this->assertSame('del día 1 al último día de cada mes', ServiceDocuments::period(1));
        $this->assertSame('del 15 de cada mes al 14 del mes siguiente', ServiceDocuments::period(15));
        $this->assertSame(['2026-12-15', '2027-01-14'], ServiceDocuments::periodFor(15, Carbon::parse('2026-12-31')));
        $this->assertSame(['2026-11-15', '2026-12-14'], ServiceDocuments::periodFor(15, Carbon::parse('2026-12-03')));
        $this->assertSame(['2027-02-01', '2027-02-28'], ServiceDocuments::periodFor(1, Carbon::parse('2027-02-10')));
    }

    public function test_company_settings_and_plans(): void
    {
        $this->company();
        $c = CompanySetting::current();
        $this->assertSame('1-32-00000-1', $c->rnc);
        $this->assertSame(2500.0, $c->planList()[1]['price']);
        $this->assertSame('Fibra Hogar 100', $c->matchPlan('FIBRA HOGAR 100')['name']);
        $this->assertSame('Fibra Hogar 200', $c->matchPlan('Plan Fibra Hogar 200 Mbps')['name']);
        $this->actingAs($this->userWithRoles('superusuario'))->put(route('admin.settings.company.update'), ['legal_name' => 'X', 'install_meters' => 1, 'install_cost' => 0,
            'reconnection_fee' => 0, 'temp_suspension_fee' => 0, 'deposit' => 0, 'suspend_after_days' => 5, 'terminate_after_months' => 3,
            'default_billing_day' => 1, 'plans' => 'Plan malo | cien | 50 | 1800'])->assertSessionHasErrors('plans');
        $this->actingAs($this->userWithRoles('superusuario'))->get(route('admin.settings'))->assertSee('Empresa y contratos');
        $this->actingAs($this->userWithRoles('gerente'))->get(route('admin.settings.company'))->assertForbidden();
        $this->actingAs($this->userWithRoles('tecnico'))->get(route('admin.settings.company'))->assertForbidden();
    }

    public function test_installation_contract_is_filled_signed_and_shown(): void
    {
        Storage::fake('local');
        $this->company();
        [$techUser, $tech] = $this->technician();
        $install = WorkOrderType::where('slug', 'instalacion')->firstOrFail();
        $o = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id, 'work_order_type_id' => $install->id,
            'client_name' => 'María Pérez', 'nic' => 'KN-10457', 'plan_name' => 'Fibra Hogar 200', 'client_phone' => '8295550101']);

        // borrador: plan del catálogo según DomISP
        $this->actingAs($techUser)->get(route('orders.document', $o))->assertOk()->assertSee('Contrato de servicio')->assertSee('value="2500"', false);
        // obligatorio antes de firmar (cuando la empresa lo exige)
        CompanySetting::current()->forceFill(['require_documents' => true])->save();
        $this->actingAs($techUser)->post(route('orders.signature', $o), ['signer_name' => 'María Pérez', 'signature_data' => 'data:image/jpeg;base64,'.self::JPEG])
            ->assertSessionHasErrors();
        // día de pago inválido y depósito mayor que la mensualidad
        $this->actingAs($techUser)->put(route('orders.document.update', $o), ['id_number' => '001-1234567-8', 'billing_day' => 10, 'plan_name' => 'Fibra Hogar 200', 'plan_price' => 2500])
            ->assertSessionHasErrors('document');
        $this->actingAs($techUser)->put(route('orders.document.update', $o), ['id_number' => '001-1234567-8', 'billing_day' => 15, 'plan_name' => 'Fibra Hogar 200', 'plan_price' => 2500, 'deposit' => 3000])
            ->assertSessionHasErrors('document');
        $this->actingAs($techUser)->put(route('orders.document.update', $o), ['id_number' => '001-1234567-8', 'billing_day' => 15, 'plan_name' => 'Fibra Hogar 200',
            'plan_down' => 200, 'plan_up' => 100, 'plan_price' => '2,500', 'min_term' => 12, 'discount' => 0, 'email' => 'maria@correo.com',
            'equipment' => [['type' => 'ONU', 'model' => 'HG8145', 'serial' => 'ABC123', 'state' => 'Nuevo', 'value' => 2500], ['type' => 'Router', 'model' => '', 'serial' => '']],
            'consent_notices' => '1'])->assertSessionHasNoErrors();
        $doc = WorkOrderDocument::where('work_order_id', $o->id)->firstOrFail();
        $this->assertSame(['contract', 'CT-'.now()->format('Y').'-00001', 'KN-10457'], [$doc->kind, $doc->number, $doc->nic]);
        $this->assertSame(0, $doc->data['min_term']);   // sin descuento no hay plazo mínimo
        $this->assertCount(1, $doc->data['equipment']);
        $this->assertTrue(ServiceDocuments::isComplete('contract', $doc->data));

        // firma: el documento queda firmado con los datos de la empresa de ese día
        $this->actingAs($techUser)->post(route('orders.signature', $o), ['signer_name' => 'María Pérez', 'signature_data' => 'data:image/jpeg;base64,'.self::JPEG])
            ->assertSessionHasNoErrors();
        $doc->refresh();
        $this->assertNotNull($doc->signed_at);
        $this->assertSame('1-32-00000-1', $doc->company['rnc']);
        CompanySetting::current()->forceFill(['rnc' => '9-99-99999-9'])->save();

        // PDFs: contrato, resumen; el texto lleva el período del día 15
        $vm = app(ServiceDocuments::class)->viewModel($o->fresh());
        $this->assertSame('1-32-00000-1', $vm['company']['rnc']);
        $this->assertSame('del 15 de cada mes al 14 del mes siguiente', $vm['billing']['period']);
        $this->assertNotNull($vm['signature']['path']);
        foreach (['contract', 'summary'] as $which) {
            $pdf = $this->actingAs($techUser)->get(route('orders.document.pdf', [$o, 'doc' => $which]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF', $pdf->getContent());
        }
        $this->assertStringContainsString('CT-', app(ServiceDocuments::class)->message($o->fresh()));

        // la oficina lo ve en la orden y en el historial del cliente; otro técnico no
        $office = $this->userWithRoles('secretaria');
        $this->actingAs($office)->get(route('orders.show', $o))->assertSee($doc->number);
        $this->actingAs($office)->get(route('orders.client-documents', 'KN-10457'))->assertOk()->assertSee($doc->number)->assertSee('Fibra Hogar 200');
        [$other] = $this->technician();
        $this->actingAs($other)->get(route('orders.document', $o))->assertForbidden();
        $this->actingAs($office)->post(route('orders.document.send', $o), ['channel' => 'whatsapp', 'to' => '8295550101'])->assertSessionHasErrors('document');   // sin API configurada
    }

    public function test_support_sheet_is_registered_per_order_and_via_the_app(): void
    {
        Storage::fake('local');
        [$techUser, $tech] = $this->technician();
        $support = WorkOrderType::where('slug', 'soporte')->firstOrFail();
        $o = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id, 'work_order_type_id' => $support->id,
            'client_name' => 'Juan Díaz', 'nic' => 'KN-200', 'description' => 'Sin Internet, LOS en rojo']);
        $token = $this->postJson('/api/mobile/v1/login', ['username' => $techUser->username, 'password' => self::PASSWORD, 'device_name' => 'Flota 1'])->json('token');
        $h = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];
        $this->withHeaders($h)->getJson('/api/mobile/v1/orders/'.$o->id)->assertOk()->assertJsonPath('data.document.kind', 'support');
        $this->withHeaders($h)->getJson('/api/mobile/v1/orders/'.$o->id.'/document')->assertOk()
            ->assertJsonPath('data.kind', 'support')->assertJsonPath('data.data.problem', 'Sin Internet, LOS en rojo');
        $this->withHeaders($h)->putJson('/api/mobile/v1/orders/'.$o->id.'/document', ['diagnosis' => 'Conector dañado', 'work_done' => 'Cambio de conector',
            'result' => 'Resuelto', 'power' => '-19.8'])->assertOk()->assertJsonPath('data.complete', true)->assertJsonPath('data.number', 'HS-'.now()->format('Y').'-00001');
        $pdf = $this->withHeaders($h)->get('/api/mobile/v1/orders/'.$o->id.'/document.pdf')->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->flushHeaders();

        // otra orden del mismo cliente: se registra su hoja al marcar «cliente no presente», aunque nadie la llene
        $o2 = WorkOrder::factory()->create(['status' => 'in_progress', 'assigned_employee_id' => $tech->id, 'work_order_type_id' => $support->id, 'nic' => 'KN-200', 'client_name' => 'Juan Díaz']);
        $this->actingAs($techUser)->put(route('orders.client-absent', $o2), ['reason' => 'No había nadie en la casa'])->assertSessionHasNoErrors();
        $this->assertSame('HS-'.now()->format('Y').'-00002', $o2->fresh()->document->number);
        $this->actingAs($this->userWithRoles('secretaria'))->get(route('orders.client-documents', 'KN-200'))->assertSee('HS-'.now()->format('Y').'-00001')->assertSee('HS-'.now()->format('Y').'-00002');
    }
}
