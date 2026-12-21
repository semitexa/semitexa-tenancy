<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\Resolution;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Lifecycle\TestStateResetRegistry;
use Semitexa\Core\Request;
use Semitexa\Core\Tenant\Layer\LocaleLayer;
use Semitexa\Core\Tenant\Layer\LocaleValue;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\TenantContextAccess;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Tenancy\Application\Console\Command\TenantListCommand;
use Semitexa\Tenancy\Application\Console\Command\TenantRunCommand;
use Semitexa\Tenancy\Application\Service\ContainerTenancyBootstrapper;
use Semitexa\Tenancy\Application\Service\EnvironmentTenantRepository;
use Semitexa\Tenancy\Application\Service\Resolver\HostLookupTenantResolver;
use Semitexa\Tenancy\Application\Service\TenancyBootstrapper;
use Semitexa\Tenancy\Application\Service\TenancyBootstrapperFactory;
use Semitexa\Tenancy\Context\TenantContext;
use Semitexa\Tenancy\Context\TenantContextStore;
use Semitexa\Tenancy\Domain\Contract\TenantHostLookupInterface;
use Semitexa\Tenancy\Domain\Contract\TenantRepositoryInterface;
use Semitexa\Tenancy\Domain\Contract\TenantResolverInterface;
use Semitexa\Tenancy\Domain\Enum\TenantStatus;
use Semitexa\Tenancy\Domain\Model\LayerDefinition;
use Semitexa\Tenancy\Domain\Model\Tenant;

/** tk-tenancy-host-tenant-repository: a host's own repository decides, on every request. */
final class HostOwnedTenantRepositoryTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    /** @var list<LayerDefinition>|null */
    private ?array $savedLayers = null;

    protected function setUp(): void
    {
        foreach (['TENANTS', 'TENANCY_STRATEGY', 'TENANCY_REQUIRED'] as $key) {
            $this->savedEnv[$key] = getenv($key);
        }
        putenv('TENANTS=env-site:Env site:active');
        putenv('TENANCY_STRATEGY=query');
        putenv('TENANCY_REQUIRED=false');
        /** @var list<LayerDefinition>|null $layers */
        $layers = self::layers()->getValue();
        $this->savedLayers = $layers;
        self::layers()->setValue(null, []);
    }

    protected function tearDown(): void
    {
        self::layers()->setValue(null, $this->savedLayers);
        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        TenantContextStore::shared()->clear();
    }

    #[Test]
    public function a_site_created_after_boot_resolves_by_its_host_on_its_next_request(): void
    {
        $sites = new RuntimeTenants();
        $store = new TenantContextStore();
        $tenancy = (new TenancyBootstrapperFactory())->create($this->container($store, $sites));

        self::assertNull($tenancy->resolve($this->request('New.Site.test:8080')));
        $before = $store->tryGet();
        $store->clear();

        $sites->add('new-site', 'new.site.test');
        self::assertNull($tenancy->resolve($this->request('New.Site.test:8080')));
        $after = $store->tryGet();
        $store->clear();

        $sites->add('new-site', 'new.site.test', TenantStatus::Suspended);
        $suspended = $tenancy->resolve($this->request('new.site.test'));

        self::assertInstanceOf(TenantContext::class, $before);
        self::assertInstanceOf(TenantContext::class, $after);
        self::assertSame(
            ['default', 'new-site', 'host', 'new.site.test', 404],
            [$before->getTenantId(), $after->getTenantId(), $after->getStrategy(), $after->getSource(), $suspended?->getStatusCode()],
        );
    }

    #[Test]
    public function a_repository_without_a_host_lookup_still_says_which_tenants_there_are(): void
    {
        $sites = new PlainRuntimeTenants();
        $store = new TenantContextStore();
        $tenancy = (new TenancyBootstrapperFactory())->create($this->container($store, $sites));

        self::assertSame(404, $tenancy->resolve($this->request('any.test', 'new-site'))?->getStatusCode());
        $sites->add('new-site');
        self::assertNull($tenancy->resolve($this->request('any.test', 'new-site')));
        self::assertSame('new-site', TenantContextAccess::tenantId($store->tryGet()));
        self::assertSame(404, $tenancy->resolve($this->request('any.test', 'env-site'))?->getStatusCode(), 'the environment is not asked as well');
    }

    #[Test]
    public function the_host_wins_and_the_other_layers_stay(): void
    {
        $sites = new RuntimeTenants();
        $sites->add('new-site', 'new.site.test');
        $configured = new class implements TenantResolverInterface {
            public function resolve(Request $request): TenantContext
            {
                return new TenantContext(new OrganizationValue('env-site'), LocaleValue::fromCode('uk'));
            }
        };
        $resolver = new HostLookupTenantResolver($sites, $configured);

        $known = $resolver->resolve($this->request('new.site.test'));
        $unknown = $resolver->resolve($this->request('other.test'));

        self::assertSame(
            ['new-site', 'uk', 'env-site'],
            [$known->getTenantId(), $known->getLayer(new LocaleLayer())?->rawValue(), $unknown->getTenantId()],
        );
    }

    #[Test]
    public function only_a_host_name_is_looked_up_and_only_a_tenant_id_is_taken(): void
    {
        $sites = new RuntimeTenants();
        $sites->add('a.cme', 'dotted.test');
        $resolver = new HostLookupTenantResolver($sites, new class implements TenantResolverInterface {
            public function resolve(Request $request): TenantContext
            {
                return TenantContext::default();
            }
        });

        foreach (["x' or 1=1", str_repeat('a', 254), '', 'ok.test', '[::1]:80'] as $host) {
            self::assertTrue($resolver->resolve($this->request($host))->isDefault());
        }
        self::assertSame(['ok.test', '[::1]'], $sites->asked);

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('The host "dotted.test" belongs to tenant "a.cme", which is no tenant id');
        $resolver->resolve($this->request('dotted.test'));
    }

    #[Test]
    public function the_containers_bootstrapper_and_the_commands_ask_it_too(): void
    {
        $sites = new RuntimeTenants();
        $sites->add('new-site', 'new.site.test');

        $bootstrapper = new ContainerTenancyBootstrapper();
        (new \ReflectionProperty($bootstrapper, 'tenants'))->setValue($bootstrapper, $sites);
        self::assertNull($bootstrapper->resolve($this->request('new.site.test')));
        self::assertSame('new-site', TenantContext::get()?->getTenantId());
        TenantContextStore::shared()->clear();

        // The commands take the container's repository through the same attribute.
        self::assertSame(
            [TenantRepositoryInterface::class, TenantRepositoryInterface::class],
            array_map(
                static fn (string $command): string => (string) (new \ReflectionProperty($command, 'tenants'))->getType(),
                array_filter(
                    [TenantListCommand::class, TenantRunCommand::class],
                    static fn (string $command): bool => (new \ReflectionProperty($command, 'tenants'))->getAttributes(InjectAsReadonly::class) !== [],
                ),
            ),
        );
    }

    /** The environment stays the default, read again after a reset as before. */
    #[Test]
    public function the_containers_face_of_the_environment_is_not_a_hosts_repository(): void
    {
        $face = new EnvironmentTenantRepository();
        self::assertTrue($face->exists('env-site')); // it keeps what it read
        $factory = new TenancyBootstrapperFactory();
        $container = $this->container(new TenantContextStore(), $face);
        $first = $factory->create($container);

        putenv('TENANTS=second:Second:active');
        TestStateResetRegistry::resetAllForTesting();
        $second = $factory->create($container);

        self::assertInstanceOf(TenancyBootstrapper::class, $first);
        self::assertInstanceOf(TenancyBootstrapper::class, $second);
        self::assertSame(
            [true, false, true],
            [$first->getRepository()->exists('env-site'), $second->getRepository()->exists('env-site'), $second->getRepository()->exists('second')],
        );
    }

    private static function layers(): \ReflectionProperty
    {
        return new \ReflectionProperty(TenancyBootstrapper::class, 'discoveredLayerDefinitions');
    }

    private function request(string $host, ?string $tenant = null): Request
    {
        return new Request(
            method: 'GET',
            uri: '/',
            headers: ['host' => $host],
            query: $tenant === null ? [] : ['tenant' => $tenant],
            post: [],
            server: [],
            cookies: [],
        );
    }

    private function container(TenantContextStoreInterface $store, TenantRepositoryInterface $tenants): ContainerInterface
    {
        return new class ([TenantContextStoreInterface::class => $store, TenantRepositoryInterface::class => $tenants, ClassDiscovery::class => $this->createStub(ClassDiscovery::class)]) implements ContainerInterface {
            /** @param array<string, object> $services */
            public function __construct(private readonly array $services)
            {
            }

            public function get(string $id): mixed
            {
                return $this->services[$id] ?? throw new \LogicException("unexpected {$id}");
            }

            public function has(string $id): bool
            {
                return isset($this->services[$id]);
            }
        };
    }
}

/** A host's repository whose tenants change while it runs, as rows in a database do. */
final class PlainRuntimeTenants implements TenantRepositoryInterface
{
    /** @var array<string, Tenant> */
    private array $tenants = [];

    public function add(string $id, TenantStatus $status = TenantStatus::Active): void
    {
        $this->tenants[$id] = new Tenant($id, ucfirst(str_replace('-', ' ', $id)), $status);
    }

    public function find(string $id): ?Tenant
    {
        return $this->tenants[$id] ?? null;
    }

    public function exists(string $id): bool
    {
        return isset($this->tenants[$id]);
    }

    public function findActive(string $id): ?Tenant
    {
        $tenant = $this->find($id);

        return $tenant?->status === TenantStatus::Active ? $tenant : null;
    }

    /** @return list<Tenant> */
    public function findAll(): array
    {
        return array_values($this->tenants);
    }
}

final class RuntimeTenants implements TenantRepositoryInterface, TenantHostLookupInterface
{
    /** @var list<string> hosts asked for */
    public array $asked = [];

    private readonly PlainRuntimeTenants $tenants;

    /** @var array<string, string> */
    private array $hosts = [];

    public function __construct()
    {
        $this->tenants = new PlainRuntimeTenants();
    }

    public function add(string $id, string $host, TenantStatus $status = TenantStatus::Active): void
    {
        $this->tenants->add($id, $status);
        $this->hosts[$host] = $id;
    }

    public function tenantIdForHost(string $host): ?string
    {
        $this->asked[] = $host;

        return $this->hosts[$host] ?? null;
    }

    public function find(string $id): ?Tenant
    {
        return $this->tenants->find($id);
    }

    public function exists(string $id): bool
    {
        return $this->tenants->exists($id);
    }

    public function findActive(string $id): ?Tenant
    {
        return $this->tenants->findActive($id);
    }

    public function findAll(): array
    {
        return $this->tenants->findAll();
    }
}
