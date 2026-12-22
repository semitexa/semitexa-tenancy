<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Application\Service\Resolver\Strategy;

use Semitexa\Tenancy\Domain\Contract\TenantResolverStrategyInterface;

use Semitexa\Core\Request;
use Semitexa\Tenancy\Application\Service\Resolver\RequestHost;
use Semitexa\Tenancy\Context\TenantContext;
use Semitexa\Tenancy\Application\Service\TenantIdSanitizer;

final class DomainStrategy implements TenantResolverStrategyInterface
{
    /** @var array<string, string> */
    private readonly array $domainToTenant;

    /**
     * @param array<string, string> $domainToTenant Exact host => tenant ID map
     */
    public function __construct(array $domainToTenant)
    {
        $normalized = [];

        foreach ($domainToTenant as $written => $tenantId) {
            $written = (string) $written;
            $domain = RequestHost::normalize($written);
            $tenantId = TenantIdSanitizer::sanitize($tenantId);

            if ($domain === null || $tenantId === null) {
                continue;
            }

            // Two tenants configured as `site.test` and `site.test.`: the plain spelling's owner keeps the host.
            if (isset($normalized[$domain]) && str_ends_with(explode(':', trim($written), 2)[0], '.')) {
                continue;
            }

            $normalized[$domain] = $tenantId;
        }

        $this->domainToTenant = $normalized;
    }

    public function resolve(Request $request): ?TenantContext
    {
        $host = RequestHost::of($request);

        if ($host === null) {
            return null;
        }

        $tenantId = $this->domainToTenant[$host] ?? null;

        if ($tenantId === null) {
            return null;
        }

        return TenantContext::fromResolution($tenantId, 'domain', $host);
    }
}
