<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Application\Service\Resolver;

use Semitexa\Core\Request;
use Semitexa\Tenancy\Application\Service\TenantIdSanitizer;
use Semitexa\Tenancy\Context\TenantContext;
use Semitexa\Tenancy\Domain\Contract\TenantHostLookupInterface;
use Semitexa\Tenancy\Domain\Contract\TenantResolverInterface;

/**
 * Asks the repository whose host a request came to, on every request: a site created while the app
 * runs is found on its next one. The repository alone decides. The tenant the configured strategies
 * found is dropped, or `<id>.<base domain>` would open a site at a host its owner never gave it;
 * the other layers (locale, environment, a project's own) stay as they resolved them.
 */
final class HostLookupTenantResolver implements TenantResolverInterface
{
    public function __construct(
        private readonly TenantHostLookupInterface $hosts,
        private readonly TenantResolverInterface $configured,
    ) {}

    public function resolve(Request $request): TenantContext
    {
        $context = $this->configured->resolve($request);
        if (!$context instanceof TenantContext) {
            throw new \LogicException(sprintf('%s must resolve to a %s.', $this->configured::class, TenantContext::class));
        }

        $host = RequestHost::of($request);
        // The client writes this header: only what can be a host name reaches the repository.
        if ($host === null || strlen($host) > 253 || preg_match('/^(?:[a-z0-9._-]+|\[[0-9a-f:.]+\])\z/', $host) !== 1) {
            return $context->withoutTenant();
        }

        $tenantId = $this->hosts->tenantIdForHost($host);
        if ($tenantId === null) {
            return $context->withoutTenant();
        }
        // Never cleaned into another id: 'a.cme' must not open the tenant 'acme'. And 'default'
        // is how a context says "no tenant": it would be served without asking if it is active.
        if ($tenantId === 'default' || TenantIdSanitizer::sanitize($tenantId) !== $tenantId) {
            throw new \UnexpectedValueException(sprintf(
                'The host "%s" belongs to tenant "%s", which is no tenant id: 1 to 64 letters, digits, "_" or "-", and not "default".',
                $host,
                $tenantId,
            ));
        }

        return $context->withTenant($tenantId, 'host', $host);
    }
}
