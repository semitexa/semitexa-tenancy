<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\Resolution\Strategy;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Tenancy\Application\Service\ConfigTenantRepository;
use Semitexa\Tenancy\Application\Service\LayerStrategy\EnvironmentStrategy;
use Semitexa\Tenancy\Application\Service\Resolver\Strategy\HeaderStrategy;
use Semitexa\Tenancy\Application\Service\Resolver\Strategy\QueryParamStrategy;
use Semitexa\Tenancy\Application\Service\Resolver\TenantResolverChain;
use Semitexa\Tenancy\Application\Service\TenantResolverHandler;
use Semitexa\Tenancy\Context\TenantContextStore;

final class HeaderStrategyTest extends TestCase
{
    #[Test]
    public function resolves_tenant_from_default_header(): void
    {
        $strategy = new HeaderStrategy();
        $request = $this->makeRequest(headers: ['X-Tenant-ID' => 'acme']);

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acme', $context->tenantId);
        $this->assertSame('header', $context->strategy);
        $this->assertSame('acme', $context->source);
    }

    #[Test]
    public function resolves_tenant_from_custom_header(): void
    {
        $strategy = new HeaderStrategy(headerName: 'X-Organization');
        $request = $this->makeRequest(headers: ['X-Organization' => 'globex']);

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('globex', $context->tenantId);
    }

    #[Test]
    public function returns_null_when_header_missing(): void
    {
        $strategy = new HeaderStrategy();
        $request = $this->makeRequest();

        $this->assertNull($strategy->resolve($request));
    }

    #[Test]
    public function returns_null_when_header_empty(): void
    {
        $strategy = new HeaderStrategy();
        $request = $this->makeRequest(headers: ['X-Tenant-ID' => '']);

        $this->assertNull($strategy->resolve($request));
    }

    #[Test]
    public function sanitizes_special_characters(): void
    {
        $strategy = new HeaderStrategy();
        $request = $this->makeRequest(headers: ['X-Tenant-ID' => 'acme<script>alert(1)</script>']);

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('acmescriptalert1script', $context->tenantId);
    }

    #[Test]
    public function returns_null_when_sanitized_value_is_empty(): void
    {
        $strategy = new HeaderStrategy();
        $request = $this->makeRequest(headers: ['X-Tenant-ID' => '!!!']);

        $this->assertNull($strategy->resolve($request));
    }

    #[Test]
    public function truncates_to_max_length(): void
    {
        $strategy = new HeaderStrategy(maxLength: 5);
        $request = $this->makeRequest(headers: ['X-Tenant-ID' => 'very-long-tenant-id']);

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('very-', $context->tenantId);
    }

    #[Test]
    public function allows_hyphens_and_underscores(): void
    {
        $strategy = new HeaderStrategy();
        $request = $this->makeRequest(headers: ['X-Tenant-ID' => 'my-tenant_01']);

        $context = $strategy->resolve($request);

        $this->assertNotNull($context);
        $this->assertSame('my-tenant_01', $context->tenantId);
    }

    #[Test]
    public function ignores_the_header_from_an_untrusted_peer(): void
    {
        // Anyone can send X-Tenant-ID; from a client that is not a trusted
        // proxy it must not choose the tenant.
        $request = $this->makeRequest(headers: ['X-Tenant-ID' => 'victim'], remoteAddr: '203.0.113.9');

        $this->assertNull((new HeaderStrategy())->resolve($request));
    }

    /** The caller's line and the gateway's come as one list; the caller writes the query too. */
    #[Test]
    #[TestWith(['my, acme', 404, null])]
    #[TestWith([', acme', 404, null])]
    #[TestWith(['!!!,acme', 404, null])]
    #[TestWith(['acme, acme', null, 'acme'])]
    #[TestWith(['', null, 'victim'])]
    public function a_header_the_caller_sent_too_opens_no_other_tenant(string $header, ?int $status, ?string $tenant): void
    {
        $store = new TenantContextStore();
        $handler = new TenantResolverHandler(
            new TenantResolverChain([new HeaderStrategy(), new QueryParamStrategy()]),
            new ConfigTenantRepository(['tenants_compact' => 'my,acme,myacme,victim']),
            $store,
        );
        try {
            $answer = $handler->handle($this->makeRequest(headers: ['X-Tenant-ID' => $header], query: ['tenant' => 'victim']));

            $this->assertSame([$status, $tenant], [$answer?->getStatusCode(), TenantContextAccess::tenantId($store->tryGet())]);
        } finally {
            $store->clear();
        }
    }

    #[Test]
    #[TestWith(['dev, staging', null])]
    #[TestWith(['staging, staging', 'staging'])]
    public function two_environments_are_none(string $header, ?string $environment): void
    {
        $strategy = new EnvironmentStrategy(new HeaderStrategy(headerName: 'X-Environment'));

        $this->assertSame($environment, $strategy->resolve($this->makeRequest(headers: ['X-Environment' => $header]))?->rawValue());
    }

    #[Test]
    public function honours_the_header_from_a_listed_trusted_proxy(): void
    {
        $previous = getenv('TRUSTED_PROXIES');
        putenv('TRUSTED_PROXIES=10.0.0.0/8');
        try {
            $request = $this->makeRequest(headers: ['X-Tenant-ID' => 'acme'], remoteAddr: '10.1.2.3');

            $this->assertSame('acme', (new HeaderStrategy())->resolve($request)?->tenantId);
        } finally {
            putenv($previous === false ? 'TRUSTED_PROXIES' : 'TRUSTED_PROXIES=' . $previous);
        }
    }

    /** Loopback by default: a gateway on the same host, which is trusted. */
    private function makeRequest(array $headers = [], string $remoteAddr = '127.0.0.1', array $query = []): Request
    {
        return new Request(
            method: 'GET',
            uri: '/',
            headers: $headers,
            query: $query,
            post: [],
            server: ['remote_addr' => $remoteAddr],
            cookies: [],
        );
    }
}
