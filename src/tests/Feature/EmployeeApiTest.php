<?php

namespace Tests\Feature;

use App\Integration\Sicf\RequestSigner;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EmployeeApiTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config(['portalkn.integration_clients' => ['sicf-rd' => self::SECRET]]);
    }

    /** Petición firmada como la hará el SICF-RD. */
    private function signed(string $method, string $uri, ?array $json = null): TestResponse
    {
        $body = $json === null ? '' : json_encode($json);
        $headers = RequestSigner::headers('sicf-rd', self::SECRET, $method, $uri, $body); // ruta + consulta
        $server = $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json'] + ($json === null ? [] : ['Content-Type' => 'application/json']));

        return $this->call($method, $uri, [], [], [], $server, $body);
    }

    public function test_list_shares_only_what_sicf_needs(): void
    {
        $e = Employee::factory()->create(['document_number' => '00112345678']);
        Employee::factory()->create(['status' => 'terminated']);

        $response = $this->signed('GET', '/api/v1/employees?status=active')->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('data.0.document_number', '00112345678')
            ->assertJsonPath('data.0.full_name', $e->fullName());
        $item = $response->json('data.0');
        foreach (['phone', 'email', 'address', 'notes'] as $private) {
            $this->assertArrayNotHasKey($private, $item, "No se comparte {$private} con el SICF.");
        }
    }

    public function test_unsigned_request_is_rejected(): void
    {
        $this->getJson('/api/v1/employees')->assertStatus(401);
    }

    public function test_query_string_is_part_of_the_signature(): void
    {
        $headers = RequestSigner::headers('sicf-rd', self::SECRET, 'GET', '/api/v1/employees?status=active', '');
        $server = $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json']);
        $this->call('GET', '/api/v1/employees?status=terminated', [], [], [], $server)->assertStatus(401);
    }

    public function test_find_by_document_accepts_dashes(): void
    {
        Employee::factory()->create(['document_number' => '00112345678']);
        $this->signed('GET', '/api/v1/employees/by-document/001-1234567-8')->assertOk()->assertJsonPath('data.document_number', '00112345678');
        $this->signed('GET', '/api/v1/employees/by-document/99999999999')->assertNotFound();
    }

    public function test_sicf_link_is_saved_audited_and_unique(): void
    {
        $a = Employee::factory()->create();
        $b = Employee::factory()->create();

        $this->signed('PUT', "/api/v1/employees/{$a->id}/sicf-link", ['sicf_employee_id' => 57])
            ->assertOk()->assertJsonPath('data.sicf_employee_id', 57);
        $this->assertSame(57, $a->fresh()->sicf_employee_id);
        $this->assertNotNull($a->fresh()->sicf_linked_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'employees.sicf_linked', 'entity_id' => $a->id, 'reason' => 'API sicf-rd']);

        $this->signed('PUT', "/api/v1/employees/{$b->id}/sicf-link", ['sicf_employee_id' => 57])->assertStatus(409);

        $this->signed('PUT', "/api/v1/employees/{$a->id}/sicf-link", ['sicf_employee_id' => null])->assertOk();
        $this->assertNull($a->fresh()->sicf_employee_id);

        $this->signed('PUT', "/api/v1/employees/{$a->id}/sicf-link", ['otro' => 1])->assertStatus(422);
    }
}
