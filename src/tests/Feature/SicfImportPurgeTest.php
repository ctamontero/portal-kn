<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 2.56 · Importar empleados del SICF (con usuarios) y eliminar usuarios desde la raíz. */
class SicfImportPurgeTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedAccess();
        config(['portalkn.sicf.base_url' => 'http://sicf.test', 'portalkn.sicf.outbound_secret' => self::SECRET]);
    }

    private function fakeSicf(): void
    {
        Http::fake(['sicf.test/api/portal/v1/employees*' => Http::response(['success' => true, 'data' => [
            ['id' => 21, 'code' => 'EMP-021', 'document_type' => 'cedula', 'document_number' => '001-1111111-1', 'first_name' => 'José', 'last_name' => 'Peña Díaz', 'is_active' => true],
            ['id' => 22, 'code' => 'EMP-022', 'document_type' => 'cedula', 'document_number' => '00122222222', 'first_name' => 'Ana', 'last_name' => 'Ruiz', 'is_active' => true],
            ['id' => 23, 'code' => 'EMP-023', 'document_type' => 'cedula', 'document_number' => '00133333333', 'first_name' => 'Luis', 'last_name' => 'Mota', 'is_active' => true],
        ]])]);
    }

    public function test_lista_e_importa_empleados_del_sicf_y_crea_usuarios(): void
    {
        $this->fakeSicf();
        $ana = Employee::factory()->create(['document_number' => '00122222222']);   // ya existe: se enlaza, no se duplica
        $rh = $this->userWithRoles('superusuario');

        $this->actingAs($rh)->get(route('people.employees.sicf-import'))->assertOk()
            ->assertSee('José')->assertSee('Ya hay ficha con esa cédula')->assertSee('jose.pena');

        $this->actingAs($rh)->post(route('people.employees.sicf-import.store'), [
            'pick' => [21, 22],
            'user' => [21 => 1],
            'username' => [21 => 'jose.pena'],
            'roles' => [21 => 'tecnico'],
        ])->assertRedirect(route('people.employees.sicf-import'))->assertSessionHas('sicf_import');

        $jose = Employee::where('sicf_employee_id', 21)->firstOrFail();
        $this->assertSame('EMP-021', $jose->code);
        $this->assertSame('00111111111', $jose->document_number);
        $this->assertSame(22, $ana->fresh()->sicf_employee_id);
        $this->assertSame(2, Employee::whereIn('sicf_employee_id', [21, 22])->count());
        $this->assertNull(Employee::where('sicf_employee_id', 23)->first(), 'Solo se importan los marcados');
        $u = User::where('username', 'jose.pena')->firstOrFail();
        $this->assertSame($jose->id, $u->employee_id);
        $this->assertTrue($u->hasRole('tecnico'));
        $this->assertTrue((bool) $u->must_change_password);
        $pwd = session('sicf_import')['users'][0]['password'];
        $this->assertNotEmpty($pwd);
        $this->assertDatabaseMissing('audit_logs', ['after' => json_encode($pwd)]);
    }

    public function test_quien_no_administra_empleados_no_importa(): void
    {
        $this->fakeSicf();
        $tec = $this->userWithRoles('tecnico');
        $this->actingAs($tec)->get(route('people.employees.sicf-import'))->assertForbidden();
        $this->actingAs($tec)->post(route('people.employees.sicf-import.store'), ['pick' => [21]])->assertForbidden();
        $this->assertSame(0, Employee::where('sicf_employee_id', 21)->count());
    }

    public function test_eliminar_desde_la_raiz_pide_doble_confirmacion_y_borra_todo(): void
    {
        $su = $this->userWithRoles('superusuario');
        $e = Employee::factory()->create();
        $victim = $this->userWithRoles('tecnico');
        $victim->forceFill(['employee_id' => $e->id, 'last_login_at' => now()])->save();
        DB::table('employee_locations')->insert(['employee_id' => $e->id, 'user_id' => $victim->id, 'source' => 'periodic',
            'latitude' => 18.45, 'longitude' => -69.6, 'recorded_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $logId = DB::table('audit_logs')->insertGetId(['action' => 'x.test', 'actor_id' => $victim->id, 'created_at' => now()]);

        // solo superusuario
        $gerente = $this->userWithRoles('gerente');
        $this->actingAs($gerente)->get(route('admin.users.purge', $victim))->assertForbidden();

        $this->actingAs($su)->get(route('admin.users.purge', $victim))->assertOk()->assertSee('employee_locations');

        // 1.ª confirmación mal
        $this->actingAs($su)->from(route('admin.users.purge', $victim))->delete(route('admin.users.purge.destroy', $victim),
            ['confirm_username' => 'otro', 'password' => self::PASSWORD, 'reason' => 'Prueba de borrado', 'understood' => 1, 'with_employee' => 1])
            ->assertSessionHasErrors('purge');
        // 2.ª confirmación mal
        $this->actingAs($su)->from(route('admin.users.purge', $victim))->delete(route('admin.users.purge.destroy', $victim),
            ['confirm_username' => $victim->username, 'password' => 'incorrecta', 'reason' => 'Prueba de borrado', 'understood' => 1, 'with_employee' => 1])
            ->assertSessionHasErrors('purge');
        $this->assertNotNull($victim->fresh());

        $this->actingAs($su)->delete(route('admin.users.purge.destroy', $victim),
            ['confirm_username' => $victim->username, 'password' => self::PASSWORD, 'reason' => 'Prueba de borrado', 'understood' => 1, 'with_employee' => 1])
            ->assertRedirect(route('admin.users.index'));

        $this->assertNull(User::find($victim->id));
        $this->assertNull(Employee::find($e->id));
        $this->assertSame(0, DB::table('employee_locations')->where('employee_id', $e->id)->count());
        $this->assertDatabaseHas('audit_logs', ['id' => $logId, 'actor_id' => null]);   // la auditoría se conserva, sin su nombre
        $this->assertDatabaseHas('audit_logs', ['action' => 'users.purged', 'actor_id' => $su->id]);
    }

    public function test_no_se_puede_eliminar_a_si_mismo_desde_la_raiz(): void
    {
        $su = $this->userWithRoles('superusuario');
        $this->actingAs($su)->from('/')->delete(route('admin.users.purge.destroy', $su),
            ['confirm_username' => $su->username, 'password' => self::PASSWORD, 'reason' => 'Prueba de borrado', 'understood' => 1])
            ->assertSessionHasErrors('purge');
        $this->assertNotNull($su->fresh());
    }
}
