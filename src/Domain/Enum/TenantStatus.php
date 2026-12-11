<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Domain\Enum;

enum TenantStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
    case Deleted = 'deleted';

    /** Words an operator writes for a tenant that is switched off. */
    private const SUSPENDED_ALIASES = ['inactive', 'disabled'];

    /**
     * A status as configured. A value that is no status is read as Suspended:
     * a tenant the operator meant to switch off and spelled differently is not
     * served, and the other tenants keep working. It used to throw a
     * ValueError while the tenant list was read, so `TENANT_X_STATUS=inactive`
     * answered every request of every tenant with 500.
     * {@see isKnown()} tells the caller to report the value.
     */
    public static function normalize(self|string|null $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        if ($value === null) {
            return self::Active;
        }

        $value = strtolower(trim($value));

        return self::tryFrom($value) ?? self::Suspended;
    }

    /** Whether a configured value names a status, or a word for Suspended. */
    public static function isKnown(string $value): bool
    {
        $value = strtolower(trim($value));

        return self::tryFrom($value) !== null || in_array($value, self::SUSPENDED_ALIASES, true);
    }
}
