<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Domain\Contract;

/**
 * A tenant repository that also knows which tenant a host belongs to.
 *
 * Implement it on the class that satisfies {@see TenantRepositoryInterface} when tenants are
 * created while the app runs (rows in a database). It is then the only one to say so: a host it
 * does not know has no tenant, whatever the environment (TENANT_{ID}_DOMAIN, TENANCY_BASE_DOMAIN,
 * TENANCY_STRATEGY) would make of the request. So a tenant is never reached by guessing its id.
 *
 * It is asked once per request, before any tenant is known: the query must not depend on one,
 * and it needs an index on the host. A cache is the implementation's own; a cached "no such
 * host" keeps a new site away until it expires.
 *
 * One instance serves the whole worker, so the class is not execution-scoped, and it does not
 * depend on the tenancy bootstrapper, which is built from it.
 */
interface TenantHostLookupInterface
{
    /**
     * @param string $host lowercase, no port, no trailing dot. The client sent it: its length and
     *        characters are checked, not that it is a well-formed name, so only look it up.
     * @return ?string the tenant's id; null when the host is no tenant's. Whether that tenant is
     *         active is asked separately ({@see TenantRepositoryInterface::findActive()}).
     */
    public function tenantIdForHost(string $host): ?string;
}
