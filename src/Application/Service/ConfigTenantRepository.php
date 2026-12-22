<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Application\Service;

use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Tenancy\Domain\Contract\TenantRepositoryInterface;
use Semitexa\Tenancy\Domain\Enum\TenantStatus;
use Semitexa\Tenancy\Domain\Model\Tenant;

/**
 * Config-based tenant repository.
 *
 * Accepts two config formats:
 *
 * 1. Compact string: "id:name:status,id:name:status,..."
 *    Passed as $config['tenants_compact'].
 *
 * 2. Detailed array: ['id' => ['name' => '...', 'status' => '...', 'config' => [...]]]
 *    Passed as $config['tenants'].
 *
 * Two ids of the compact list that differ only in case are one tenant to MySQL, whose tenant
 * columns ignore case: the first is served, the other is not, and details go to the first only when
 * they name its exact id. A detailed `clinic` beside a listed
 * `Clinic` is no such pair, an environment variable's name cannot say the case: it is that one
 * tenant, found under both spellings and listed once, as `clinic`: a host arrives in lower case, so
 * that is the id its requests carry, and its files and cache keys are under it.
 *
 * Details add to the listed tenant: what they do not say (a name, a status) stays as listed.
 */
final class ConfigTenantRepository implements TenantRepositoryInterface
{
    /** @var array<string, Tenant> */
    private array $tenants = [];

    /** @var array<string, true> lower-case ids the compact list has in more than one spelling */
    private array $refused = [];

    /** @var array<string, string> the id as listed => the lower-case one its details were given under */
    private array $spelled = [];

    public function __construct(array $config)
    {
        if (isset($config['tenants_compact']) && $config['tenants_compact'] !== '') {
            $this->parseCompact($config['tenants_compact']);
        }

        if (isset($config['tenants']) && is_array($config['tenants'])) {
            $listed = [];
            foreach (array_keys($this->tenants) as $id) {
                $listed[strtolower((string) $id)] = (string) $id;
            }
            foreach ($config['tenants'] as $id => $data) {
                $id = (string) $id;
                // Whose they are cannot be told: a variable's name is upper case for both of the pair.
                if (isset($this->refused[strtolower($id)]) && !isset($this->tenants[$id])) {
                    continue;
                }
                $own = isset($this->tenants[$id]) ? $id : ($listed[strtolower($id)] ?? $id);
                $known = $this->tenants[$own] ?? null;
                if ($own !== $id) {
                    $this->spelled[$own] = $id;
                    unset($this->tenants[$own]);
                }
                $this->tenants[$id] = new Tenant(
                    id: $id,
                    name: $data['name'] ?? $known->name ?? $id,
                    status: self::status($id, $data['status'] ?? $known?->status),
                    config: $data['config'] ?? [],
                );
            }
        }
    }

    public function find(string $id): ?Tenant
    {
        return $this->tenants[$id] ?? $this->tenants[$this->spelled[$id] ?? ''] ?? null;
    }

    public function exists(string $id): bool
    {
        return $this->find($id) !== null;
    }

    public function findActive(string $id): ?Tenant
    {
        $tenant = $this->find($id);

        return ($tenant !== null && $tenant->status === TenantStatus::Active) ? $tenant : null;
    }

    /** @return Tenant[] */
    public function findAll(): array
    {
        return array_values($this->tenants);
    }

    private function parseCompact(string $value): void
    {
        $entries = explode(',', $value);
        $listed = []; // lower-case id => the id as first written

        foreach ($entries as $entry) {
            $entry = trim($entry);

            if ($entry === '') {
                continue;
            }

            $parts = explode(':', $entry, 3);
            $id = trim($parts[0]);

            if ($id === '') {
                continue;
            }

            $twin = $listed[strtolower($id)] ??= $id;
            if ($twin !== $id) {
                $this->refused[strtolower($id)] = true;
                StaticLoggerBridge::error('tenancy', sprintf(
                    'TENANTS lists "%s" and "%s", which differ only in case: the database reads one\'s rows for the other. "%s" is not served; give it another id.',
                    $twin,
                    $id,
                    $id,
                ));

                continue;
            }

            $this->tenants[$id] = new Tenant(
                id: $id,
                name: isset($parts[1]) ? trim($parts[1]) : $id,
                status: self::status($id, isset($parts[2]) ? trim($parts[2]) : null),
            );
        }
    }

    /** The configured status; a value that is none is not served, and said in the log. */
    private static function status(string|int $id, mixed $value): TenantStatus
    {
        if ($value instanceof TenantStatus) {
            return $value;
        }
        $value = is_string($value) ? $value : null;
        if ($value !== null && !TenantStatus::isKnown($value)) {
            StaticLoggerBridge::warning('tenancy', sprintf(
                'Tenant "%s" has status "%s", which is none of %s (inactive and disabled mean suspended): it is not served.',
                (string) $id,
                $value,
                implode(', ', array_map(static fn (TenantStatus $case): string => $case->value, TenantStatus::cases())),
            ));
        }

        return TenantStatus::normalize($value);
    }
}
