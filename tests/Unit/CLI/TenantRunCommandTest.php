<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Tests\Unit\CLI;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Tenancy\Application\Console\Command\TenantRunCommand;
use Semitexa\Tenancy\Context\CoroutineContextStore;
use Semitexa\Tenancy\Application\Service\ConfigTenantRepository;
use Semitexa\Core\Event\EventDispatcherInterface;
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
    protected function tearDown(): void
    {
        CoroutineContextStore::clearFallback();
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

    /** @var list<array{string, string}> from => to */
    private array $switches = [];

    private function command(ConfigTenantRepository $tenants): TenantRunCommand
    {
        $events = $this->createStub(EventDispatcherInterface::class);
        $events->method('dispatch')->willReturnCallback(function (object $event): void {
            if ($event instanceof TenantSwitched) {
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
