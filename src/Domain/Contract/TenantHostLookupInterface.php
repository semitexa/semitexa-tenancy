<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Domain\Contract;

/**
 * A tenant repository that also knows which tenant a host belongs to.
 *
 * Implement it on the class that satisfies {@see TenantRepositoryInterface} when tenants are
 * created while the app runs (rows in a database). Its answer wins over the hosts in the
 * environment (TENANT_{ID}_DOMAIN and the rest), which are read once per worker.
 *
 * It is asked once per request, before any tenant is known: the query must not depend on one,
 * and it needs an index on the host. A cache is the implementation's own; a cached "no such
 * host" keeps a new site away until it expires.
 */
interface TenantHostLookupInterface
{
    /**
     * @param string $host lowercase, no port
     * @return ?string the tenant's id; null when the host is not one this repository knows, and
     *         the environment then decides. Whether that tenant is active is asked separately
     *         ({@see TenantRepositoryInterface::findActive()}).
     */
    public function tenantIdForHost(string $host): ?string;
}
