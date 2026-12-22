<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\Identification;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Tenancy\Application\Service\ConfigTenantRepository;
use Semitexa\Tenancy\Domain\Enum\TenantStatus;
use Semitexa\Tenancy\Domain\Model\Tenant;

final class ConfigTenantRepositoryTest extends TestCase
{
    #[Test]
    public function parses_compact_format(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme Corp:active,globex:Globex Inc:suspended',
        ]);

        $acme = $repo->find('acme');
        $this->assertNotNull($acme);
        $this->assertSame('acme', $acme->id);
        $this->assertSame('Acme Corp', $acme->name);
        $this->assertSame(TenantStatus::Active, $acme->status);

        $globex = $repo->find('globex');
        $this->assertNotNull($globex);
        $this->assertSame('Globex Inc', $globex->name);
        $this->assertSame(TenantStatus::Suspended, $globex->status);
    }

    #[Test]
    public function compact_format_defaults_status_to_active(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme Corp',
        ]);

        $acme = $repo->find('acme');
        $this->assertNotNull($acme);
        $this->assertSame(TenantStatus::Active, $acme->status);
    }

    #[Test]
    public function compact_format_defaults_name_to_id(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme',
        ]);

        $acme = $repo->find('acme');
        $this->assertNotNull($acme);
        $this->assertSame('acme', $acme->name);
    }

    #[Test]
    public function compact_format_skips_empty_entries(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme Corp:active,,  ,globex:Globex:active',
        ]);

        $this->assertCount(2, $repo->findAll());
    }

    #[Test]
    public function compact_format_trims_whitespace(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => ' acme : Acme Corp : active ',
        ]);

        $acme = $repo->find('acme');
        $this->assertNotNull($acme);
        $this->assertSame('Acme Corp', $acme->name);
    }

    #[Test]
    public function parses_detailed_format(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants' => [
                'acme' => [
                    'name' => 'Acme Corp',
                    'status' => 'active',
                    'config' => ['db' => 'acme_db'],
                ],
                'globex' => [
                    'name' => 'Globex Inc',
                    'status' => 'suspended',
                ],
            ],
        ]);

        $acme = $repo->find('acme');
        $this->assertNotNull($acme);
        $this->assertSame('Acme Corp', $acme->name);
        $this->assertSame(TenantStatus::Active, $acme->status);
        $this->assertSame(['db' => 'acme_db'], $acme->config);

        $globex = $repo->find('globex');
        $this->assertNotNull($globex);
        $this->assertSame(TenantStatus::Suspended, $globex->status);
        $this->assertSame([], $globex->config);
    }

    #[Test]
    public function detailed_format_defaults_name_to_id(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants' => [
                'acme' => ['status' => 'active'],
            ],
        ]);

        $acme = $repo->find('acme');
        $this->assertNotNull($acme);
        $this->assertSame('acme', $acme->name);
    }

    #[Test]
    public function find_returns_null_for_unknown_id(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme:active',
        ]);

        $this->assertNull($repo->find('unknown'));
    }

    #[Test]
    public function exists_returns_true_for_known_id(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme:active',
        ]);

        $this->assertTrue($repo->exists('acme'));
        $this->assertFalse($repo->exists('unknown'));
    }

    #[Test]
    public function find_active_returns_tenant_when_active(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme:active',
        ]);

        $this->assertNotNull($repo->findActive('acme'));
    }

    #[Test]
    public function find_active_returns_null_when_suspended(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme:suspended',
        ]);

        $this->assertNull($repo->findActive('acme'));
    }

    #[Test]
    public function find_active_returns_null_when_deleted(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme:deleted',
        ]);

        $this->assertNull($repo->findActive('acme'));
    }

    #[Test]
    public function find_active_returns_null_for_unknown(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme:active',
        ]);

        $this->assertNull($repo->findActive('unknown'));
    }

    #[Test]
    public function find_all_returns_all_tenants(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme:active,globex:Globex:suspended',
        ]);

        $all = $repo->findAll();
        $this->assertCount(2, $all);
    }

    #[Test]
    public function empty_config_produces_empty_repository(): void
    {
        $repo = new ConfigTenantRepository([]);

        $this->assertCount(0, $repo->findAll());
        $this->assertNull($repo->find('anything'));
    }

    #[Test]
    public function empty_compact_string_produces_empty_repository(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => '',
        ]);

        $this->assertCount(0, $repo->findAll());
    }

    #[Test]
    public function detailed_format_overrides_compact_for_same_id(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Compact Name:active',
            'tenants' => [
                'acme' => ['name' => 'Detailed Name', 'status' => 'suspended'],
            ],
        ]);

        $acme = $repo->find('acme');
        $this->assertNotNull($acme);
        $this->assertSame('Detailed Name', $acme->name);
        $this->assertSame(TenantStatus::Suspended, $acme->status);
    }

    /** tk-orm-tenant-scope-ignores-case: MySQL compares tenant columns without case, so such a pair shares its rows. */
    #[Test]
    public function of_two_listed_ids_that_differ_only_in_case_the_first_is_served(): void
    {
        $slot = new \ReflectionProperty(StaticLoggerBridge::class, 'logger');
        $before = $slot->getValue();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($this->stringContains('"Clinic" and "clinic"'));
        StaticLoggerBridge::set($logger);
        try {
            $repo = new ConfigTenantRepository([
                'tenants_compact' => 'Clinic:A:active,acme:Acme,clinic:B:active,acme:Acme again',
                // Its details must not bring it back.
                'tenants' => ['clinic' => ['name' => 'B', 'status' => 'active']],
            ]);
        } finally {
            $slot->setValue(null, $before);
        }

        $this->assertSame(['Clinic', 'acme'], array_map(static fn (Tenant $t): string => $t->id, $repo->findAll()));
        $this->assertFalse($repo->exists('clinic'));
        $this->assertSame('Acme again', $repo->find('acme')?->name, 'the same id twice is the later entry, as before');
    }

    /** The environment gives detail ids in lower case, whatever the listed spelling was. */
    #[Test]
    public function details_bring_no_third_spelling_of_a_pair_and_reach_the_first_by_its_exact_id(): void
    {
        $slot = new \ReflectionProperty(StaticLoggerBridge::class, 'logger');
        $before = $slot->getValue();
        StaticLoggerBridge::set($this->createStub(LoggerInterface::class));
        try {
            $served = static fn (string $listed): array => array_map(
                static fn (Tenant $t): array => [$t->id, $t->name],
                (new ConfigTenantRepository(['tenants_compact' => $listed, 'tenants' => ['clinic' => ['name' => 'Detailed']]]))->findAll(),
            );

            $this->assertSame([['Clinic', 'A']], $served('Clinic:A,CLINIC:B'));
            $this->assertSame([['clinic', 'Detailed']], $served('clinic:A,Clinic:B'));
        } finally {
            $slot->setValue(null, $before);
        }
    }

    /** TENANT_CLINIC_DOMAIN beside TENANTS=Clinic is that site's own setting, and its host goes on being served. */
    #[Test]
    public function details_of_a_listed_id_in_another_case_stay_served(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'Clinic:A:active',
            'tenants' => ['clinic' => ['config' => ['domain' => 'clinic.test']]],
        ]);

        // verify:accept-test-change one tenant under both spellings, not two: work done once per tenant ran twice for it (review, tenancy#47)
        // Listed as its requests name it: a sweep under another spelling misses their files and cache keys.
        $this->assertSame(['clinic'], array_map(static fn (Tenant $t): string => $t->id, $repo->findAll()));
        foreach (['Clinic', 'clinic'] as $spelling) {
            $tenant = $repo->findActive($spelling);
            $this->assertSame(['clinic', 'A', ['domain' => 'clinic.test']], [$tenant?->id, $tenant?->name, $tenant?->config]);
            $this->assertTrue($repo->exists($spelling));
        }
    }

    /** A domain set for a suspended site made it active again, and dropped its name. */
    #[Test]
    public function details_that_say_no_status_leave_the_listed_one(): void
    {
        foreach (['acme', 'Acme'] as $listed) {
            $repo = new ConfigTenantRepository([
                'tenants_compact' => $listed . ':Acme Site:suspended',
                'tenants' => ['acme' => ['config' => ['domain' => 'acme.test']]],
            ]);

            $tenant = $repo->find('acme');
            $this->assertSame(['acme', 'Acme Site', TenantStatus::Suspended], [$tenant?->id, $tenant?->name, $tenant?->status]);
            $this->assertNull($repo->findActive('acme'));
            $this->assertNull($repo->findActive($listed));
        }
    }
}
