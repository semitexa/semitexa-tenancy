<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Request;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Core\Tenant\Layer\OrganizationLayer;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Tenancy\Attribute\AsTenancyLayersProvider;
use Semitexa\Tenancy\Context\TenantContextStore;
use Semitexa\Tenancy\Domain\Model\LayerDefinition;
use Semitexa\Tenancy\Application\Service\Resolver\MultilayerTenantResolver;
use Semitexa\Tenancy\Application\Service\Resolver\TenantResolverChain;
use Semitexa\Tenancy\Application\Service\LayerStrategy\OrganizationStrategy;
use Semitexa\Tenancy\Application\Service\Resolver\Strategy\PathStrategy;
use Semitexa\Tenancy\Application\Service\TenancyBootstrapper;
use Semitexa\Tenancy\Application\Service\TenancyLayersProvider;

final class TenancyBootstrapperTest extends TestCase
{
    private mixed $foundBefore;

    protected function setUp(): void
    {
        $this->foundBefore = self::found()->getValue();
        self::found()->setValue(null, null);
    }

    protected function tearDown(): void
    {
        self::found()->setValue(null, $this->foundBefore);
    }

    /** What the process has found once is kept for all of it. */
    private static function found(): \ReflectionProperty
    {
        return new \ReflectionProperty(TenancyBootstrapper::class, 'discoveredLayerDefinitions');
    }

    #[Test]
    public function auto_creates_class_discovery_when_none_is_injected(): void
    {
        $bootstrapper = new TenancyBootstrapper(new TenantContextStore());

        $this->assertInstanceOf(MultilayerTenantResolver::class, $bootstrapper->getResolver());
    }

    #[Test]
    public function uses_injected_class_discovery_for_multilayer_resolution(): void
    {
        $classDiscovery = $this->createMock(ClassDiscovery::class);
        $classDiscovery->expects($this->once())->method('initialize');
        $classDiscovery->expects($this->once())
            ->method('findClassesWithAttribute')
            ->with(AsTenancyLayersProvider::class)
            ->willReturn([TestTenancyLayersProvider::class]);

        $bootstrapper = new TenancyBootstrapper(new TenantContextStore(), $classDiscovery);

        $this->assertInstanceOf(MultilayerTenantResolver::class, $bootstrapper->getResolver());
    }

    #[Test]
    public function falls_back_to_strategy_chain_when_no_layer_providers_are_discovered(): void
    {
        $classDiscovery = $this->createMock(ClassDiscovery::class);
        $classDiscovery->expects($this->once())->method('initialize');
        $classDiscovery->expects($this->once())
            ->method('findClassesWithAttribute')
            ->with(AsTenancyLayersProvider::class)
            ->willReturn([]);

        $bootstrapper = new TenancyBootstrapper(new TenantContextStore(), $classDiscovery);

        $this->assertInstanceOf(TenantResolverChain::class, $bootstrapper->getResolver());
    }

    /** @return iterable<string, array{string, string, ?string}> */
    public static function strategies(): iterable
    {
        yield 'a header' => ['true', 'header', 'header'];
        yield 'the host first, then a path' => ['true', ' subdomain , path', 'path'];
        yield 'a zero is a name too' => ['true', '0,,', '0'];
        yield 'the host' => ['true', 'subdomain', null];
        yield 'nothing said' => ['true', '', null];
        yield 'tenancy is off' => ['false', 'header', null];
    }

    /** The package's own provider is always there and asks the host, so a strategy named beside it chose nothing, silently. */
    #[Test]
    #[DataProvider('strategies')]
    public function a_strategy_that_is_not_read_is_named_in_the_log(string $enabled, string $strategy, ?string $named): void
    {
        $before = ['TENANCY_ENABLED' => getenv('TENANCY_ENABLED'), 'TENANCY_STRATEGY' => getenv('TENANCY_STRATEGY')];
        $log = $this->createMock(LoggerInterface::class);
        $log->expects($named === null ? self::never() : self::once())->method('warning')->with(self::stringContains('does not read TENANCY_STRATEGY=' . $named . ':'));
        $bridge = new \ReflectionProperty(StaticLoggerBridge::class, 'logger');
        $loggerBefore = $bridge->getValue();
        putenv('TENANCY_ENABLED=' . $enabled);
        putenv('TENANCY_STRATEGY=' . $strategy);
        StaticLoggerBridge::set($log);
        try {
            new TenancyBootstrapper(new TenantContextStore());
        } finally {
            $bridge->setValue(null, $loggerBefore);
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function addresses(): iterable
    {
        yield 'both name a tenant' => ['/globex/orders', 'globex'];
        yield 'only the host does' => ['/orders', 'acme'];
    }

    /**
     * tk-tenancy-own-provider-loses-to-the-host-by-class-order: the last answer held, in the order the autoloader gives
     * the classes, which an optimized one changes.
     */
    #[Test]
    #[DataProvider('addresses')]
    public function a_provider_beside_the_packages_own_is_asked_first_in_whatever_order_they_are_found(string $path, string $tenant): void
    {
        foreach ([[PathTenants::class, TenancyLayersProvider::class], [TenancyLayersProvider::class, PathTenants::class]] as $found) {
            self::assertSame($tenant, $this->tenantOf($path, $found), implode(', ', $found));
        }
    }

    /** "default" is no tenant, nor is an empty name: whoever is asked next may know one, and where nobody does the context has none. */
    #[Test]
    public function the_first_that_names_a_tenant_decides(): void
    {
        $named = static fn (string ...$tenants): string => (new MultilayerTenantResolver(array_merge(...array_map(PathTenants::named(...), $tenants))))
            ->resolve(new Request('GET', '/', [], [], [], [], []))->getTenantId();

        self::assertSame('acme', $named('acme', 'globex'));
        self::assertSame('acme', $named('default', 'acme', 'globex'));
        self::assertSame('acme', $named('', ' ', 'acme'));
        self::assertSame('acme', $named('acme', 'default'));
        self::assertSame('default', $named('default', 'default'));
    }

    /** By its name it would come last, and the package keeps its classes where a project keeps its modules. */
    #[Test]
    public function a_provider_of_the_project_is_asked_before_one_of_a_package(): void
    {
        $root = sys_get_temp_dir() . '/tenants-' . bin2hex(random_bytes(6));
        $files = ['ZProjectTenants' => '/src/ZProjectTenants.php', 'APackageTenants' => '/vendor/acme/plugin/src/modules/Shop/APackageTenants.php'];
        $project = new \ReflectionProperty(ProjectRoot::class, 'root');
        $before = $project->getValue();
        try {
            foreach ($files as $class => $file) {
                mkdir(dirname($root . $file), 0o700, true);
                file_put_contents($root . $file, "<?php final class {$class} { public function layers(): array { return \\" . PathTenants::class . "::named('{$class}'); } }");
                require $root . $file;
            }
            // verify:accept-test-change the names are literals now, so that one sorts after the other needs no assertion
            $project->setValue(null, (string) realpath($root));
            foreach ([array_keys($files), array_reverse(array_keys($files))] as $found) {
                self::assertSame('ZProjectTenants', $this->tenantOf('/globex/orders', $found), implode(', ', $found));
            }
        } finally {
            $project->setValue(null, $before);
            foreach ($files as $file) {
                @unlink($root . $file);
                for ($dir = dirname($root . $file); $dir !== dirname($root) && @rmdir($dir); $dir = dirname($dir));
            }
        }
    }

    /** @param list<string> $found the providers, as discovery gives them */
    private function tenantOf(string $path, array $found): string
    {
        self::found()->setValue(null, null);
        $discovery = $this->createStub(ClassDiscovery::class);
        $discovery->method('findClassesWithAttribute')->willReturn($found);
        $before = getenv('TENANCY_BASE_DOMAIN');
        putenv('TENANCY_BASE_DOMAIN=shop.test');
        try {
            $context = (new TenancyBootstrapper(new TenantContextStore(), $discovery))->getResolver()
                ->resolve(new Request('GET', $path, ['Host' => 'acme.shop.test'], [], [], [], []));
        } finally {
            putenv($before === false ? 'TENANCY_BASE_DOMAIN' : 'TENANCY_BASE_DOMAIN=' . $before);
        }

        return $context->getLayer(new OrganizationLayer())?->rawValue() ?? '';
    }

    #[Test]
    public function a_failing_layer_provider_surfaces_a_boot_diagnostic(): void
    {
        // A tenant-layer provider that throws must not vanish: its isolation
        // layer drops from the resolved set, so a silent skip weakens tenant
        // scoping with no signal.
        $diagnostics = \Semitexa\Core\Discovery\BootDiagnostics::begin();
        $classDiscovery = $this->createMock(ClassDiscovery::class);
        $classDiscovery->method('findClassesWithAttribute')
            ->with(AsTenancyLayersProvider::class)
            ->willReturn([ThrowingTenancyLayersProvider::class]);

        new TenancyBootstrapper(new TenantContextStore(), $classDiscovery);

        $warnings = array_filter(
            $diagnostics->getWarnings(),
            static fn ($w): bool => $w->component === 'TenancyBootstrapper',
        );
        $this->assertNotSame([], $warnings, 'A failing tenant-layer provider must surface a diagnostic.');
        $this->assertStringContainsString('isolation layer is absent', reset($warnings)->message);
    }

    #[Test]
    public function a_provider_without_a_layers_method_surfaces_a_boot_diagnostic(): void
    {
        $diagnostics = \Semitexa\Core\Discovery\BootDiagnostics::begin();
        $classDiscovery = $this->createMock(ClassDiscovery::class);
        $classDiscovery->method('findClassesWithAttribute')
            ->with(AsTenancyLayersProvider::class)
            ->willReturn([MalformedTenancyLayersProvider::class]);

        new TenancyBootstrapper(new TenantContextStore(), $classDiscovery);

        $warnings = array_filter(
            $diagnostics->getWarnings(),
            static fn ($w): bool => $w->component === 'TenancyBootstrapper',
        );
        $this->assertNotSame([], $warnings, 'A provider without layers() must surface a diagnostic.');
        $this->assertStringContainsString('no layers() method', reset($warnings)->message);
    }
}

/** Takes the tenant from the first segment of the path, when that is globex. */
#[AsTenancyLayersProvider]
final class PathTenants
{
    /** @return list<LayerDefinition> */
    public function layers(): array
    {
        return [new LayerDefinition(new OrganizationLayer(), new OrganizationStrategy(new PathStrategy(prefixes: ['globex'])))];
    }

    /** @return list<LayerDefinition> */
    public static function named(string $tenant): array
    {
        return [new LayerDefinition(new OrganizationLayer(), new class ($tenant) {
            public function __construct(private readonly string $tenant) {}

            public function resolve(Request $request): OrganizationValue
            {
                return new OrganizationValue($this->tenant, $this->tenant);
            }
        })];
    }
}

#[AsTenancyLayersProvider]
final class ThrowingTenancyLayersProvider
{
    /** @return list<LayerDefinition> */
    public function layers(): array
    {
        throw new \RuntimeException('layer provider boom');
    }
}

#[AsTenancyLayersProvider]
final class MalformedTenancyLayersProvider
{
    // Deliberately no layers() method.
}

#[AsTenancyLayersProvider]
final class TestTenancyLayersProvider
{
    /** @return list<LayerDefinition> */
    public function layers(): array
    {
        return [
            new LayerDefinition(
                layer: new TestTenantLayer(),
                strategy: new class () {
                    public function resolve(mixed $request): null
                    {
                        return null;
                    }
                },
            ),
        ];
    }
}

final class TestTenantLayer implements TenantLayerInterface
{
    public function id(): string
    {
        return 'test';
    }

    public function defaultValue(): TenantLayerValueInterface
    {
        throw new \LogicException('Not needed in this test.');
    }
}
