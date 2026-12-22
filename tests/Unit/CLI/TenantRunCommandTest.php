<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\CLI;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Tenancy\Application\Console\Command\TenantRunCommand;
use Semitexa\Tenancy\Context\CoroutineContextStore;
use Semitexa\Tenancy\Application\Service\ConfigTenantRepository;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Lifecycle\CarriedContext;
use Semitexa\Core\Lifecycle\PerRequestStateRegistry;
use Semitexa\Core\Support\CoroutineLocal;
use Semitexa\Core\Tenant\DefaultTenantContext;
use Semitexa\Core\Tenant\DefaultTenantContextStore;
use Semitexa\Core\Tenant\Layer\LocaleLayer;
use Semitexa\Core\Tenant\Layer\LocaleValue;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Tenancy\Context\TenantContext;
use Semitexa\Tenancy\Context\TenantContextStore;
use Semitexa\Tenancy\Domain\Event\TenantSwitched;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class TenantRunCommandTest extends TestCase
{
    /** What a run writes for the whole process: every static of these is put back. */
    private const PROCESS_STATE = [
        TenantContextStore::class,
        DefaultTenantContextStore::class,
        PerRequestStateRegistry::class,
        CarriedContext::class,
        CoroutineLocal::class,
    ];

    /** @var list<array{\ReflectionProperty, mixed}> */
    private array $savedState = [];

    protected function setUp(): void
    {
        foreach (self::PROCESS_STATE as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                $this->savedState[] = [$property, $property->getValue()];
            }
        }
    }

    protected function tearDown(): void
    {
        CoroutineContextStore::clearFallback();
        foreach ($this->savedState as [$property, $value]) {
            $property->setValue(null, $value);
        }
    }

    #[Test]
    public function fails_for_unknown_tenant(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme Corp:active',
        ]);

        $command = $this->command($repo);
        $app = new Application();
        $app->add($command);

        $tester = new CommandTester($command);
        $tester->execute([
            'tenant' => 'unknown',
            'cmd' => ['list'],
        ]);

        $this->assertStringContainsString('not found or not active', $tester->getDisplay());
        $this->assertSame(1, $tester->getStatusCode());
    }

    #[Test]
    public function fails_for_suspended_tenant(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'suspended:Suspended Corp:suspended',
        ]);

        $command = $this->command($repo);
        $app = new Application();
        $app->add($command);

        $tester = new CommandTester($command);
        $tester->execute([
            'tenant' => 'suspended',
            'cmd' => ['list'],
        ]);

        $this->assertStringContainsString('not found or not active', $tester->getDisplay());
        $this->assertSame(1, $tester->getStatusCode());
    }

    #[Test]
    public function sets_context_and_runs_command(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme Corp:active',
        ]);

        // Create a test command that captures the tenant context
        $capturedTenantId = null;
        $testCommand = new class($capturedTenantId) extends Command {
            public function __construct(private ?string &$capturedTenantId)
            {
                parent::__construct('test:context');
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                $context = CoroutineContextStore::get();
                $this->capturedTenantId = $context?->tenantId;
                $output->writeln('OK');
                return Command::SUCCESS;
            }
        };

        $runCommand = $this->command($repo);
        $app = new Application();
        $app->setAutoExit(false);
        $app->add($runCommand);
        $app->add($testCommand);

        $tester = new CommandTester($runCommand);
        $tester->execute([
            'tenant' => 'acme',
            'cmd' => ['test:context'],
        ]);

        $this->assertSame('acme', $capturedTenantId);
        $this->assertSame(0, $tester->getStatusCode());
    }

    #[Test]
    public function clears_context_after_execution(): void
    {
        $repo = new ConfigTenantRepository([
            'tenants_compact' => 'acme:Acme Corp:active',
        ]);

        $runCommand = $this->command($repo);
        $app = new Application();
        $app->setAutoExit(false);
        $app->add($runCommand);
        $app->add(new class extends Command {
            public function __construct()
            {
                parent::__construct('test:noop');
            }

            protected function execute(InputInterface $input, OutputInterface $output): int
            {
                return Command::SUCCESS;
            }
        });

        $tester = new CommandTester($runCommand);
        $tester->execute([
            'tenant' => 'acme',
            'cmd' => ['test:noop'],
        ]);

        // Context should be cleared after tenant:run completes
        $this->assertNull(CoroutineContextStore::get());
    }

    /** The container's dispatcher reaches the command: who listens hears the switch and the switch back. */
    #[Test]
    public function says_when_it_enters_and_leaves_the_tenant(): void
    {
        $command = $this->command(new ConfigTenantRepository(['tenants_compact' => 'acme:Acme Corp:active']));
        $app = new Application();
        $app->setAutoExit(false);
        $app->add($command);

        (new CommandTester($command))->execute(['tenant' => 'acme', 'cmd' => ['list']]);

        $this->assertSame([['default', 'acme'], ['acme', 'default']], $this->switches);
    }

    /**
     * Review, tenancy#45: bin/semitexa exits after a command. The nested run must not, or the
     * process ends inside it and the tenant is never left.
     */
    #[Test]
    public function the_nested_command_does_not_end_the_process(): void
    {
        $command = $this->command(new ConfigTenantRepository(['tenants_compact' => 'acme:Acme Corp:active']));
        // Records instead of running: a real run with auto-exit on would end the test process.
        $app = new class extends Application {
            /** @var list<bool> */
            public array $autoExitDuringRun = [];

            public function run(?InputInterface $input = null, ?OutputInterface $output = null): int
            {
                $this->autoExitDuringRun[] = $this->isAutoExitEnabled();

                return 3;
            }
        };
        $app->add($command);
        $tester = new CommandTester($command);

        $this->assertSame(3, $tester->execute(['tenant' => 'acme', 'cmd' => ['list']]));
        $this->assertSame([[false], true], [$app->autoExitDuringRun, $app->isAutoExitEnabled()]);
        $this->assertSame([['default', 'acme'], ['acme', 'default']], $this->switches);
    }

    /** Review, tenancy#45: a listener that throws on the way in leaves no tenant behind. */
    #[Test]
    public function a_listener_that_throws_on_entry_does_not_leave_the_tenant_set(): void
    {
        $command = $this->command(new ConfigTenantRepository(['tenants_compact' => 'acme:Acme Corp:active']));
        $this->throwOnEntering = 'acme';
        (new Application())->add($command);

        try {
            (new CommandTester($command))->execute(['tenant' => 'acme', 'cmd' => ['list']]);
            $this->fail('the listener\'s failure was swallowed');
        } catch (\RuntimeException $e) {
            $this->assertSame('listener failed', $e->getMessage());
        }

        $this->assertNull(TenantContextStore::shared()->tryGet());
        $this->assertSame([['acme', 'default']], $this->switches);
    }

    /** Review, tenancy#45: the nested command's work is done; a failing listener must not make it look undone. */
    #[Test]
    public function a_listener_that_throws_on_leaving_does_not_change_the_commands_status(): void
    {
        $command = $this->command(new ConfigTenantRepository(['tenants_compact' => 'acme:Acme Corp:active']));
        $this->throwOnEntering = 'default';
        (new Application())->add($command);
        $tester = new CommandTester($command);

        $this->assertSame(0, $tester->execute(['tenant' => 'acme', 'cmd' => ['list']]));
        $this->assertStringContainsString('a listener of TenantSwitched failed: listener failed', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $this->assertNull(TenantContextStore::shared()->tryGet());
        $this->assertSame([['default', 'acme']], $this->switches);
    }

    /** Review, tenancy#45: the store takes any context, so what it held goes back whichever class it is. */
    #[Test]
    public function a_context_of_another_class_is_put_back(): void
    {
        $command = $this->command(new ConfigTenantRepository(['tenants_compact' => 'acme:Acme Corp:active']));
        (new Application())->add($command);
        $held = new DefaultTenantContext();
        $held->setLayers(new OrganizationValue('globex'), LocaleValue::fromCode('uk'));
        TenantContextStore::shared()->set($held);

        $status = (new CommandTester($command))->execute(['tenant' => 'acme', 'cmd' => ['list']]);

        $this->assertSame([0, $held], [$status, TenantContextStore::shared()->tryGet()]);
        // And the event names the tenant the store holds again, not the default one.
        $this->assertSame([['globex', 'acme'], ['acme', 'globex']], $this->switches);
        $this->assertSame('uk', $this->entered?->getLayer(new LocaleLayer())?->rawValue());
    }

    private ?string $throwOnEntering = null;

    /** The context the last switch entered. */
    private ?TenantContext $entered = null;

    /** @var list<array{string, string}> from => to */
    private array $switches = [];

    private function command(ConfigTenantRepository $tenants): TenantRunCommand
    {
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): void {
            if ($event instanceof TenantSwitched) {
                if (self::tenantOf($event->current) === $this->throwOnEntering) {
                    throw new \RuntimeException('listener failed');
                }
                $this->entered = $event->current;
                $this->switches[] = [self::tenantOf($event->previous), self::tenantOf($event->current)];
            }
        });

        // As console boot builds it: no constructor arguments, then the injected properties.
        $command = new TenantRunCommand();
        foreach (['tenants' => $tenants, 'tenantContextStore' => TenantContextStore::shared(), 'events' => $events] as $name => $service) {
            (new \ReflectionProperty($command, $name))->setValue($command, $service);
        }

        return $command;
    }

    private static function tenantOf(?TenantContext $context): string
    {
        return $context?->getTenantId() ?? 'none';
    }
}
