<?php

namespace Tests\Feature;

use Illuminate\Http\Middleware\TrustProxies;
use Tests\TestCase;

class TrustedProxyHttpsTest extends TestCase
{
    private string|false $originalTrustedProxies;

    private ?string $originalEnvValue;

    private ?string $originalServerValue;

    protected function setUp(): void
    {
        $this->originalTrustedProxies = getenv('TRUSTED_PROXIES');
        $this->originalEnvValue = $_ENV['TRUSTED_PROXIES'] ?? null;
        $this->originalServerValue = $_SERVER['TRUSTED_PROXIES'] ?? null;

        $this->setTrustedProxiesEnvironment('127.0.0.1');
        TrustProxies::flushState();

        parent::setUp();

        $this->registerSecureStatusRoute();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        TrustProxies::flushState();
        $this->restoreEnvironmentValue('TRUSTED_PROXIES', $this->originalTrustedProxies);
        $this->restoreArrayValue('_ENV', 'TRUSTED_PROXIES', $this->originalEnvValue);
        $this->restoreArrayValue('_SERVER', 'TRUSTED_PROXIES', $this->originalServerValue);
    }

    public function test_forwarded_https_is_secure_when_the_proxy_ip_is_trusted(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('/_test/proxy-security')
            ->assertOk()
            ->assertJson(['secure' => true]);
    }

    public function test_forwarded_https_is_ignored_when_the_proxy_ip_is_not_trusted(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.25'])
            ->withHeader('X-Forwarded-Proto', 'https')
            ->get('/_test/proxy-security')
            ->assertOk()
            ->assertJson(['secure' => false]);
    }

    public function test_forwarded_https_is_ignored_when_no_proxy_is_configured(): void
    {
        $this->setTrustedProxiesEnvironment(null);
        TrustProxies::flushState();
        $this->refreshApplication();
        $this->registerSecureStatusRoute();

        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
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

    private function setTrustedProxiesEnvironment(?string $value): void
    {
        if ($value === null) {
            putenv('TRUSTED_PROXIES');
            unset($_ENV['TRUSTED_PROXIES'], $_SERVER['TRUSTED_PROXIES']);

            return;
        }

        putenv("TRUSTED_PROXIES={$value}");
        $_ENV['TRUSTED_PROXIES'] = $value;
        $_SERVER['TRUSTED_PROXIES'] = $value;
    }

    private function restoreEnvironmentValue(string $name, string|false $value): void
    {
        if ($value === false) {
            putenv($name);

            return;
        }

        putenv("{$name}={$value}");
    }

    private function restoreArrayValue(string $arrayName, string $key, ?string $value): void
    {
        if ($value === null) {
            unset($GLOBALS[$arrayName][$key]);

            return;
        }

        $GLOBALS[$arrayName][$key] = $value;
    }
}
