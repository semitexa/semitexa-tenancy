<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Application\Service\Resolver\Strategy;

use Semitexa\Tenancy\Domain\Contract\TenantResolverStrategyInterface;

use Semitexa\Core\Request;
use Semitexa\Tenancy\Context\TenantContext;
use Semitexa\Tenancy\Application\Service\TenantIdSanitizer;

/**
 * Tenant from a request header (X-Tenant-ID by default) — honoured only when
 * the request comes from a trusted proxy: loopback, or a peer listed in
 * TRUSTED_PROXIES, the same rule as X-Forwarded-Proto.
 *
 * A header is something any client can send. Trusted from anyone, it let an
 * anonymous caller pick whichever tenant it liked; the header strategy is for
 * a gateway in front of the app that authenticates the caller and sets (or
 * overwrites) the header itself.
 */
final class HeaderStrategy implements TenantResolverStrategyInterface
{
    /** What two values in one header come to: an id no tenant has, so the request is refused. */
    public const NOBODY = ',';

    public function __construct(
        private readonly string $headerName = 'X-Tenant-ID',
        private readonly int $maxLength = 64,
    ) {}

    public function resolve(Request $request): ?TenantContext
    {
        if (!$request->isTrustedForwardedRequest()) {
            return null;
        }

        $value = $request->getHeader($this->headerName);

        if ($value === null || $value === '') {
            return null;
        }

        // Two of them: the caller sent one as well, and the gateway added its own. With the comma cleaned away they
        // would name a third tenant, and passed over they would leave the choice to the path or the query, which
        // the caller writes too.
        $named = array_unique(array_map(trim(...), explode(',', $value)));
        $tenantId = count($named) > 1 ? self::NOBODY : TenantIdSanitizer::sanitize($named[0], $this->maxLength);

        if ($tenantId === null) {
            return null;
        }

        return TenantContext::fromResolution($tenantId, 'header', $value);
    }
}
