<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\Resolution\Strategy;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Request;
use Semitexa\Tenancy\Application\Service\Resolver\Strategy\DomainStrategy;

final class DomainStrategyTest extends TestCase
{
    #[Test]
    public function resolves_tenant_from_exact_domain(): void
    {
        $strategy = new DomainStrategy([
            'semitexa.test' => 'semitexa',
        ]);

        $context = $strategy->resolve($this->makeRequest('semitexa.test'));

        $this->assertNotNull($context);
        $this->assertSame('semitexa', $context->tenantId);
        $this->assertSame('domain', $context->strategy);
        $this->assertSame('semitexa.test', $context->source);
    }

    #[Test]
    public function returns_null_for_unknown_domain(): void
    {
        $strategy = new DomainStrategy([
            'semitexa.test' => 'semitexa',
        ]);

        $this->assertNull($strategy->resolve($this->makeRequest('demo.semitexa.test')));
    }

    #[Test]
    public function strips_port_and_normalizes_case(): void
    {
        $strategy = new DomainStrategy([
            'demo.semitexa.test' => 'demo',
        ]);

        $context = $strategy->resolve($this->makeRequest('DEMO.SEMITEXA.TEST:8080'));

        $this->assertNotNull($context);
        $this->assertSame('demo', $context->tenantId);
        $this->assertSame('demo.semitexa.test', $context->source);
    }

    /** Review, tenancy#45: both spellings are one host, and the plain one's owner keeps it in either order. */
    #[Test]
    public function of_two_tenants_on_one_host_the_plain_spelling_keeps_it(): void
    {
        $owners = [];
        foreach ([['Shop.test' => 'plain', 'shop.test.' => 'dotted'], ['shop.test.' => 'dotted', 'Shop.test' => 'plain']] as $map) {
            foreach (['shop.test', 'shop.test.'] as $host) {
                $owners[] = (new DomainStrategy($map))->resolve($this->makeRequest($host))?->tenantId;
            }
        }
        $owners[] = (new DomainStrategy(['shop.test.' => 'dotted']))->resolve($this->makeRequest('shop.test'))?->tenantId;

        $this->assertSame(['plain', 'plain', 'plain', 'plain', 'dotted'], $owners);
    }

    private function makeRequest(string $host): Request
    {
        return new Request(
            method: 'GET',
            uri: '/',
            headers: [],
            query: [],
            post: [],
            server: ['HTTP_HOST' => $host],
            cookies: [],
        );
    }
}
