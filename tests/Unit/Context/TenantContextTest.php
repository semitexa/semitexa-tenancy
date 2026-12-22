<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\Context;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Tenant\Layer\LocaleLayer;
use Semitexa\Core\Tenant\Layer\LocaleValue;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Tenancy\Context\TenantContext;
use Semitexa\Tenancy\Exception\TenantRequiredException;

final class TenantContextTest extends TestCase
{
    #[Test]
    public function default_factory_creates_default_context(): void
    {
        $context = TenantContext::default();

        $this->assertSame('default', $context->tenantId);
        $this->assertSame('none', $context->strategy);
        $this->assertNull($context->source);
    }

    #[Test]
    public function is_default_returns_true_for_default_context(): void
    {
        $context = TenantContext::default();

        $this->assertTrue($context->isDefault());
    }

    #[Test]
    public function is_default_returns_false_for_real_tenant(): void
    {
        $context = TenantContext::fromResolution('tenant-1', 'header', 'X-Tenant-ID');

        $this->assertFalse($context->isDefault());
    }

    #[Test]
    public function require_tenant_id_returns_id_for_real_tenant(): void
    {
        $context = TenantContext::fromResolution('tenant-1', 'header', 'X-Tenant-ID');

        $this->assertSame('tenant-1', $context->requireTenantId());
    }

    #[Test]
    public function require_tenant_id_throws_for_default_context(): void
    {
        $context = TenantContext::default();

        $this->expectException(TenantRequiredException::class);

        $context->requireTenantId();
    }

    #[Test]
    public function for_serialization_returns_null_for_default(): void
    {
        $context = TenantContext::default();

        $this->assertNull($context->forSerialization());
    }

    #[Test]
    public function for_serialization_returns_array_for_real_tenant(): void
    {
        $context = TenantContext::fromResolution('tenant-1', 'subdomain', 'tenant-1.example.com');

        $result = $context->forSerialization();

        $this->assertSame([
            'tenantId' => 'tenant-1',
            'strategy' => 'subdomain',
        ], $result);
    }

    #[Test]
    public function from_queue_payload_creates_context_with_queue_source(): void
    {
        $payload = [
            'tenantId' => 'tenant-1',
            'strategy' => 'header',
        ];

        $context = TenantContext::fromQueuePayload($payload);

        $this->assertSame('tenant-1', $context->tenantId);
        $this->assertSame('header', $context->strategy);
        $this->assertSame('queue', $context->source);
    }

    #[Test]
    public function from_queue_payload_defaults_strategy_to_queue(): void
    {
        $payload = [
            'tenantId' => 'tenant-1',
        ];

        $context = TenantContext::fromQueuePayload($payload);

        $this->assertSame('queue', $context->strategy);
        $this->assertSame('queue', $context->source);
    }

    #[Test]
    public function context_is_readonly(): void
    {
        $context = TenantContext::fromResolution('tenant-1', 'header', 'X-Tenant-ID');

        $this->assertSame('tenant-1', $context->tenantId);
        $this->assertSame('header', $context->strategy);
        $this->assertSame('X-Tenant-ID', $context->source);
    }

    /**
     * Review, tenancy#45: only default() itself stands for "nothing was resolved". Whether a context
     * is that is not found out by building the environment's defaults, which a wrong value throws from.
     */
    #[Test]
    public function another_tenant_keeps_resolved_layers_whatever_the_environments_defaults_are(): void
    {
        $locale = getenv('TENANCY_DEFAULT_LOCALE');
        $resolved = new TenantContext(new OrganizationValue('default'), LocaleValue::fromCode('uk'));
        $unresolved = TenantContext::default();
        $touched = TenantContext::default();
        $touched->setLayer(new LocaleLayer(), LocaleValue::fromCode('uk'));
        $emptied = TenantContext::default();
        $emptied->setLayers();
        putenv('TENANCY_DEFAULT_LOCALE=english');
        try {
            $seen = array_map(static function (TenantContext $context): array {
                $acme = $context->withTenant('acme', 'host');

                return [$acme->getTenantId(), $acme->hasLayer(new LocaleLayer()), $acme->getLayer(new LocaleLayer())?->rawValue()];
            }, ['resolved' => $resolved, 'unresolved' => $unresolved, 'touched' => $touched, 'nothing set' => $emptied]);
        } finally {
            putenv($locale === false ? 'TENANCY_DEFAULT_LOCALE' : 'TENANCY_DEFAULT_LOCALE=' . $locale);
        }

        self::assertSame(
            ['resolved' => ['acme', true, 'uk'], 'unresolved' => ['acme', false, LocaleValue::default()->rawValue()], 'touched' => ['acme', true, 'uk'], 'nothing set' => ['acme', false, LocaleValue::default()->rawValue()]],
            $seen,
        );
    }
}
