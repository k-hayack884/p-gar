<?php

namespace Tests\Feature;

use Illuminate\Http\Middleware\TrustProxies;
use Tests\TestCase;

class TrustedProxyHttpsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->registerSecureStatusRoute();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        TrustProxies::flushState();
    }

    public function test_forwarded_https_is_secure_when_the_proxy_ip_is_trusted(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1']]);

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('/_test/proxy-security')
            ->assertOk()
            ->assertJson(['secure' => true]);
    }

    public function test_forwarded_https_is_ignored_when_the_proxy_ip_is_not_trusted(): void
    {
        config(['trustedproxy.proxies' => ['127.0.0.1']]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('/_test/proxy-security')
            ->assertOk()
            ->assertJson(['secure' => false]);
    }

    public function test_forwarded_https_is_ignored_when_no_proxy_is_configured(): void
    {
        TrustProxies::flushState();

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('/_test/proxy-security')
            ->assertOk()
            ->assertJson(['secure' => false]);
    }

    public function test_forwarded_https_is_ignored_for_an_untrusted_forge_host(): void
    {
        TrustProxies::flushState();

        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.25',
            'HTTP_HOST' => 'evil.on-forge.com',
        ])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('/_test/proxy-security')
            ->assertOk()
            ->assertJson(['secure' => false]);
    }

    public function test_forwarded_https_is_ignored_for_an_untrusted_vapor_host(): void
    {
        TrustProxies::flushState();

        $this->withServerVariables([
            'REMOTE_ADDR' => '198.51.100.25',
            'HTTP_HOST' => 'x.on-vapor.com',
        ])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('/_test/proxy-security')
            ->assertOk()
            ->assertJson(['secure' => false]);
    }

    private function registerSecureStatusRoute(): void
    {
        $this->app['router']->get('/_test/proxy-security', function () {
            return response()->json(['secure' => request()->isSecure()]);
        });
    }
}
