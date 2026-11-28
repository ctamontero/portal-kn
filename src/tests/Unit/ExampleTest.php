<?php

namespace Tests\Unit;

use App\Integration\Sicf\RequestSigner;
use PHPUnit\Framework\TestCase;

class ExampleTest extends TestCase
{
    public function test_signature_is_deterministic_and_path_normalized(): void
    {
        $a = RequestSigner::sign('k', 'get', 'portal/api/v1/ping', 100, 'abc', '');
        $b = RequestSigner::sign('k', 'GET', '/portal/api/v1/ping', 100, 'abc', '');
        $this->assertSame($a, $b);
        $this->assertNotSame($a, RequestSigner::sign('k', 'GET', '/portal/api/v1/ping', 100, 'abc', '{}'));
    }
}
