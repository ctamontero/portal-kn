<?php

namespace Tests\Feature;

use App\Integration\Sicf\RequestSigner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignedIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'clave-de-prueba-de-al-menos-32-caracteres-0123456789';

    protected function setUp(): void
    {
        parent::setUp();
        config(['portalkn.integration_clients' => ['sicf-rd' => self::SECRET]]);
    }

    /** GET sin cuerpo (getJson enviaría "[]" como cuerpo y cambiaría la firma). */
    private function ping(array $headers = [])
    {
        return $this->get('/api/v1/ping', $headers + ['Accept' => 'application/json']);
    }

    private function headers(string $secret = self::SECRET, ?int $timestamp = null, ?string $nonce = null): array
    {
        $timestamp ??= time();
        $nonce ??= bin2hex(random_bytes(16));

        return [
            'X-KN-Client' => 'sicf-rd',
            'X-KN-Timestamp' => (string) $timestamp,
            'X-KN-Nonce' => $nonce,
            'X-KN-Signature' => RequestSigner::sign($secret, 'GET', '/api/v1/ping', $timestamp, $nonce, ''),
        ];
    }

    public function test_valid_signature_is_accepted_and_recorded(): void
    {
        $this->ping($this->headers())
            ->assertOk()->assertJson(['success' => true, 'system' => 'portal-kn', 'client' => 'sicf-rd']);
        $this->assertDatabaseHas('integration_requests', ['client' => 'sicf-rd', 'status' => 200]);
    }

    public function test_missing_or_unknown_client_is_rejected(): void
    {
        $this->ping()->assertStatus(401);
        $this->ping(['X-KN-Client' => 'otro'] + $this->headers())->assertStatus(401);
    }

    public function test_bad_signature_is_rejected(): void
    {
        $this->ping($this->headers('otra-clave-de-al-menos-32-caracteres-xxxxxxxx'))
            ->assertStatus(401)->assertJson(['message' => 'Firma inválida.']);
    }

    public function test_expired_request_is_rejected(): void
    {
        $this->ping($this->headers(timestamp: time() - RequestSigner::WINDOW_SECONDS - 5))
            ->assertStatus(401)->assertJson(['message' => 'Petición vencida o con reloj desfasado.']);
    }

    public function test_replayed_nonce_is_rejected(): void
    {
        $headers = $this->headers();
        $this->ping($headers)->assertOk();
        $this->ping($headers)->assertStatus(401)->assertJson(['message' => 'Petición repetida.']);
    }

    public function test_short_secret_disables_the_client(): void
    {
        config(['portalkn.integration_clients' => ['sicf-rd' => 'corta']]);
        $this->ping($this->headers('corta'))->assertStatus(401);
    }
}
