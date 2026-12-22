<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Application\Service;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Tenant\TenantDirectoryInterface;
use Semitexa\Tenancy\Domain\Contract\TenantRepositoryInterface;

/**
 * The tenant repository as core asks it, the project's own one included: the same
 * answer {@see TenantResolverHandler} gives a request of that tenant.
 */
#[SatisfiesServiceContract(of: TenantDirectoryInterface::class)]
final class TenantDirectory implements TenantDirectoryInterface
{
    #[InjectAsReadonly]
    protected TenantRepositoryInterface $tenants;

    public function exists(string $tenantId): bool
    {
        return $this->tenants->exists($tenantId);
    }

    public function isActive(string $tenantId): bool
    {
        return $this->tenants->findActive($tenantId) !== null;
    }
}
