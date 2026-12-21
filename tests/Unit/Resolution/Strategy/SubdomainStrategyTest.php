<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\Resolution\Strategy;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Request;
use Semitexa\Tenancy\Application\Service\Resolver\Strategy\SubdomainStrategy;

final class SubdomainStrategyTest extends TestCase
{
    #[Test]
    public function resolves_tenant_from_subdomain(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: 'acme.example.com');

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acme', $context->tenantId);
        $this->assertSame('subdomain', $context->strategy);
        $this->assertSame('acme.example.com', $context->source);
    }

    #[Test]
    public function returns_null_for_base_domain(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: 'example.com');

        $this->assertNull($strategy->resolve($request));
    }

    #[Test]
    public function returns_null_for_two_part_domain_bug_fix(): void
    {
        // This was Bug #1 — previously, 'example.com' would resolve 'example' as tenant
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: 'example.com');

        $this->assertNull($strategy->resolve($request));
    }

    #[Test]
    public function returns_null_for_unrelated_domain(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: 'other-site.org');

        $this->assertNull($strategy->resolve($request));
    }

    #[Test]
    public function returns_null_for_multi_level_subdomain(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: 'sub.acme.example.com');

        $this->assertNull($strategy->resolve($request));
    }

    #[Test]
    public function strips_port_from_host(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: 'acme.example.com:8080');

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acme', $context->tenantId);
    }

    #[Test]
    public function normalizes_host_to_lowercase(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: 'ACME.Example.COM');

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acme', $context->tenantId);
    }

    #[Test]
    public function returns_null_for_empty_host(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: '');

        $this->assertNull($strategy->resolve($request));
    }

    #[Test]
    public function falls_back_to_server_name(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = new Request(
            method: 'GET',
            uri: '/',
            headers: [],
            query: [],
            post: [],
            server: ['SERVER_NAME' => 'acme.example.com'],
            cookies: [],
        );

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acme', $context->tenantId);
    }

    #[Test]
    public function falls_back_to_http_host(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = new Request(
            method: 'GET',
            uri: '/',
            headers: [],
            query: [],
            post: [],
            server: ['HTTP_HOST' => 'acme.example.com:8080'],
            cookies: [],
        );

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acme', $context->tenantId);
        $this->assertSame('acme.example.com', $context->source);
    }

    #[Test]
    public function falls_back_to_lowercase_server_name(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = new Request(
            method: 'GET',
            uri: '/',
            headers: [],
            query: [],
            post: [],
            server: ['server_name' => 'acme.example.com'],
            cookies: [],
        );

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acme', $context->tenantId);
    }

    #[Test]
    public function sanitizes_subdomain(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: 'ac!me.example.com');

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acme', $context->tenantId);
    }

    #[Test]
    public function returns_null_when_sanitized_subdomain_is_empty(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'example.com');
        $request = $this->makeRequest(host: '!!!.example.com');

        $this->assertNull($strategy->resolve($request));
    }

    /**
     * Regression: under Swoole, RequestFactory::fromSwoole() places the Host
     * header in $request->headers['host'] and leaves $request->server with
     * keys like request_method/request_uri/server_port — never HTTP_HOST.
     * Earlier versions of this strategy read getServer('HTTP_HOST'), which
     * silently failed on every real request. This test pins the fix.
     */
    #[Test]
    public function resolves_tenant_from_swoole_shaped_request(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'localhost');
        $request = new Request(
            method: 'GET',
            uri: '/tenancy',
            headers: ['host' => 'acme.localhost'],
            query: [],
            post: [],
            server: [
                'request_method' => 'GET',
                'request_uri' => '/tenancy',
                'server_port' => '9502',
                'remote_addr' => '127.0.0.1',
                'swoole_server' => '1',
            ],
            cookies: [],
        );

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acme', $context->tenantId);
        $this->assertSame('subdomain', $context->strategy);
        $this->assertSame('acme.localhost', $context->source);
    }

    #[Test]
    public function resolves_tenant_when_host_header_carries_port_swoole_shape(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'localhost');
        $request = new Request(
            method: 'GET',
            uri: '/',
            headers: ['host' => 'demo.localhost:9502'],
            query: [],
            post: [],
            server: [],
            cookies: [],
        );

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('demo', $context->tenantId);
        $this->assertSame('demo.localhost', $context->source);
    }

    /**
     * Build a Request matching the shape RequestFactory::fromSwoole() produces:
     * the Host header lives in $headers['host'] (lowercased), never in $server.
     */
    /** Review, tenancy#45: `TENANCY_BASE_DOMAIN=example.com.` is example.com, as it is in a request. */
    #[Test]
    public function a_base_domain_is_compared_the_way_a_host_is(): void
    {
        $strategy = new SubdomainStrategy(baseDomain: 'Example.com.');

        $this->assertSame(
            ['acme', 'acme', null, null],
            array_map(fn (string $host): ?string => $strategy->resolve($this->makeRequest(host: $host))?->tenantId, ['acme.example.com', 'acme.example.com.', 'example.com', 'acme.other.com']),
        );
    }

    private function makeRequest(string $host = ''): Request
    {
        return new Request(
            method: 'GET',
            uri: '/',
            headers: $host !== '' ? ['host' => $host] : [],
            query: [],
            post: [],
            server: [],
            cookies: [],
        );
    }
}
