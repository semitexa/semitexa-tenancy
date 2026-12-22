<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Domain\Contract;

use Semitexa\Tenancy\Domain\Model\Tenant;

/**
 * The tenants of an install. Never keep two whose ids differ only in case: MySQL compares tenant
 * columns without case, so each would read the other's rows.
 */
interface TenantRepositoryInterface
{
    public function find(string $id): ?Tenant;

    public function exists(string $id): bool;

    public function findActive(string $id): ?Tenant;

    /** @return Tenant[] */
    public function findAll(): array;
}
