<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\Resolution;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Lifecycle\CarriedContext;
use Semitexa\Core\Lifecycle\PerRequestStateRegistry;
use Semitexa\Core\Lifecycle\TestStateResetRegistry;
use Semitexa\Core\Request;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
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
use Semitexa\Tenancy\Application\Service\TenancyLayersProvider;
use Semitexa\Tenancy\Context\TenantContext;
use Semitexa\Tenancy\Context\TenantContextStore;
use Semitexa\Tenancy\Domain\Contract\TenantHostLookupInterface;
use Semitexa\Tenancy\Domain\Contract\TenantRepositoryInterface;
use Semitexa\Tenancy\Domain\Contract\TenantResolverInterface;
use Semitexa\Tenancy\Domain\Enum\TenantStatus;
use Semitexa\Tenancy\Domain\Model\Tenant;

/** tk-tenancy-host-tenant-repository: a host's own repository decides, on every request. */
final class HostOwnedTenantRepositoryTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    /** What resolving a tenant writes for the whole process: every static of these is put back. */
    private const PROCESS_STATE = [
        TenancyBootstrapper::class,
        TenantContextStore::class,
        DefaultTenantContextStore::class,
        PerRequestStateRegistry::class,
        TestStateResetRegistry::class,
        CarriedContext::class,
        CoroutineLocal::class,
    ];

    /** @var list<array{\ReflectionProperty, mixed}> */
    private array $savedState = [];

    protected function setUp(): void
    {
        foreach (['TENANTS', 'TENANCY_STRATEGY', 'TENANCY_REQUIRED', 'TENANCY_BASE_DOMAIN'] as $key) {
            $this->savedEnv[$key] = getenv($key);
        }
        putenv('TENANTS=env-site:Env site:active');
        putenv('TENANCY_STRATEGY=query');
        putenv('TENANCY_REQUIRED=false');
        foreach (self::PROCESS_STATE as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                $this->savedState[] = [$property, $property->getValue()];
            }
        }
        self::layers()->setValue(null, []);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        TenantContextStore::shared()->clear();
        foreach ($this->savedState as [$property, $value]) {
            $property->setValue(null, $value);
        }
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
        $seen = [];
        // A configured tenant, and none: the locale resolved beside it stays either way (review, tenancy#45).
        foreach (['env-site', 'default'] as $organization) {
            $configured = new class ($organization) implements TenantResolverInterface {
                public function __construct(private string $organization)
                {
                }

                public function resolve(Request $request): TenantContext
                {
                    return new TenantContext(new OrganizationValue($this->organization), LocaleValue::fromCode('uk'));
                }
            };
            $resolver = new HostLookupTenantResolver($sites, $configured);
            $known = $resolver->resolve($this->request('new.site.test'));
            $unknown = $resolver->resolve($this->request('other.test'));
            $seen[$organization] = [$known->getTenantId(), $known->getLayer(new LocaleLayer())?->rawValue(), $unknown->getTenantId(), $unknown->getLayer(new LocaleLayer())?->rawValue()];
        }

        self::assertSame(['env-site' => ['new-site', 'uk', 'default', 'uk'], 'default' => ['new-site', 'uk', 'default', 'uk']], $seen);
    }

    /**
     * Security review of tenancy#45: with the layers a real site resolves through, a host the
     * repository does not own opened a tenant by its id, `<id>.<base domain>` or a bare `<id>.`.
     */
    #[Test]
    #[DataProvider('baseDomains')]
    public function no_other_host_opens_a_tenant_by_its_id(string $baseDomain): void
    {
        putenv('TENANCY_BASE_DOMAIN=' . $baseDomain);
        self::layers()->setValue(null, (new TenancyLayersProvider())->layers());
        $sites = new RuntimeTenants();
        $sites->add('17', 'shop.test');
        $sites->add('18', 'hidden.test');
        $store = new TenantContextStore();
        $tenancy = (new TenancyBootstrapperFactory())->create($this->container($store, $sites));

        $served = [];
        foreach (['shop.test', 'SHOP.test.:443', '18.', '18.:80', '18.cloud.test', '18.cloud.test, x', 'other.test'] as $host) {
            self::assertNull($tenancy->resolve($this->request($host)));
            $served[$host] = TenantContextAccess::tenantId($store->tryGet());
            $store->clear();
        }

        self::assertSame(
            ['shop.test' => '17', 'SHOP.test.:443' => '17', '18.' => null, '18.:80' => null, '18.cloud.test' => null, '18.cloud.test, x' => null, 'other.test' => null],
            $served,
        );
    }

    /** @return iterable<string, array{string}> */
    public static function baseDomains(): iterable
    {
        yield 'a base domain' => ['cloud.test'];
        yield 'none' => [''];
    }

    #[Test]
    public function only_a_host_name_is_looked_up_and_only_a_tenant_id_is_taken(): void
    {
        $sites = new RuntimeTenants();
        $sites->add('a.cme', 'dotted.test');
        $sites->add('default', 'root.test', TenantStatus::Suspended);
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

        foreach (['dotted.test' => 'a.cme', 'root.test' => 'default'] as $host => $id) {
            try {
                $resolver->resolve($this->request($host));
                self::fail($host . ' was given a tenant');
            } catch (\UnexpectedValueException $e) {
                self::assertStringStartsWith(sprintf('The host "%s" belongs to tenant "%s", which is no tenant id: ', $host, $id), $e->getMessage());
            }
        }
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
