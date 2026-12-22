<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Tenant\TenantDirectoryInterface;
use Semitexa\Tenancy\Application\Service\ConfigTenantRepository;
use Semitexa\Tenancy\Application\Service\TenantDirectory;

/** tk-tenancy-restored-tenant-still-active: core asks this before it enters a tenant again. */
final class TenantDirectoryTest extends TestCase
{
    #[Test]
    public function it_answers_from_the_tenant_repository(): void
    {
        $directory = new TenantDirectory();
        (new \ReflectionProperty(TenantDirectory::class, 'tenants'))->setValue($directory, new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme:active,dormant:Dormant:suspended,gone:Gone:deleted',
        ]));

        $answers = [];
        foreach (['acme', 'dormant', 'gone', 'ghost'] as $id) {
            $answers[$id] = [$directory->exists($id), $directory->isActive($id)];
        }

        self::assertSame(
            ['acme' => [true, true], 'dormant' => [true, false], 'gone' => [true, false], 'ghost' => [false, false]],
            $answers,
        );
    }

    #[Test]
    public function it_is_bound_to_the_core_contract(): void
    {
        $attributes = (new \ReflectionClass(TenantDirectory::class))->getAttributes(SatisfiesServiceContract::class);

        self::assertCount(1, $attributes);
        self::assertSame(TenantDirectoryInterface::class, $attributes[0]->newInstance()->of);
    }
}
