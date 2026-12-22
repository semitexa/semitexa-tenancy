<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Application\Console\Command;

use Semitexa\Core\Attribute\AsCommand;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Console\BaseCommand;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Tenant\Layer\EnvironmentLayer;
use Semitexa\Core\Tenant\Layer\LocaleLayer;
use Semitexa\Core\Tenant\Layer\OrganizationLayer;
use Semitexa\Core\Tenant\Layer\ThemeLayer;
use Semitexa\Core\Tenant\TenantContextInterface;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Tenancy\Context\TenantContext;
use Semitexa\Tenancy\Domain\Event\TenantSwitched;
use Semitexa\Tenancy\Domain\Contract\TenantRepositoryInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Execute a CLI command within a specific tenant context.
 *
 * Usage:
 *   bin/semitexa tenant:run acme cache:clear
 *   bin/semitexa tenant:run globex queue:work
 */
#[AsCommand(name: 'tenant:run', description: 'Execute a command in a specific tenant context')]
class TenantRunCommand extends BaseCommand
{
    #[InjectAsReadonly]
    protected TenantRepositoryInterface $tenants;

    #[InjectAsReadonly]
    protected TenantContextStoreInterface $tenantContextStore;

    #[InjectAsReadonly]
    protected EventDispatcherInterface $events;

    protected function configure(): void
    {
        $this->setName('tenant:run')
            ->setDescription('Execute a command in a specific tenant context')
            ->addArgument('tenant', InputArgument::REQUIRED, 'Tenant ID')
            ->addArgument('cmd', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Command and its arguments');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $tenantId = $input->getArgument('tenant');
        $cmdParts = $input->getArgument('cmd');

        // Validate tenant exists and is active
        $tenant = $this->tenants->findActive($tenantId);

        if ($tenant === null) {
            $io->error(sprintf('Tenant "%s" not found or not active.', $tenantId));
            return Command::FAILURE;
        }

        // Set tenant context for the CLI session, preserving previous
        $context = TenantContext::fromResolution($tenantId, 'cli', 'tenant:run');
        $previous = $this->swapFallback($context);
        $previousEventContext = self::forEvent($previous);

        $application = $this->getApplication();
        $autoExit = $application?->isAutoExitEnabled() ?? false;

        // From here on everything is undone: a listener that throws must not leave the tenant set.
        try {
            $this->events->dispatch(new TenantSwitched(
                previous: $previousEventContext,
                current: $context,
            ));

            $io->text(sprintf('Running in tenant context: %s (%s)', $tenant->name, $tenant->id));

            if ($application === null) {
                $io->error('Could not access the console application.');
                return Command::FAILURE;
            }

            $commandInput = new StringInput(implode(' ', $cmdParts));

            // An application that exits after a command would end the process here, inside the
            // nested one, and never leave the tenant. The outer run exits with this same status.
            $application->setAutoExit(false);

            return $application->run($commandInput, $output);
        } finally {
            $application?->setAutoExit($autoExit);
            $this->swapFallback($previous);

            try {
                $this->events->dispatch(new TenantSwitched(
                    previous: $context,
                    current: $previousEventContext,
                ));
            } catch (\Throwable $e) {
                // The command has done its work: its status stays, or someone would run it again.
                $io->warning(sprintf('Left the tenant context, but a listener of TenantSwitched failed: %s', $e->getMessage()));
            }
        }
    }

    /**
     * What the event says of a context the store held. The event carries Tenancy's own class, so
     * another implementation is described by a copy of the layers it holds (review, tenancy#45).
     */
    private static function forEvent(?TenantContextInterface $held): TenantContext
    {
        if ($held instanceof TenantContext) {
            return $held;
        }
        $layers = [];
        foreach ([new OrganizationLayer(), new LocaleLayer(), new EnvironmentLayer(), new ThemeLayer()] as $layer) {
            $value = $held?->hasLayer($layer) === true ? $held->getLayer($layer) : null;
            if ($value !== null) {
                $layers[] = $value;
            }
        }

        return $layers === [] ? TenantContext::default() : new TenantContext(...$layers);
    }

    /** @return TenantContextInterface|null what the store held, whichever implementation it is: it goes back as it was */
    private function swapFallback(?TenantContextInterface $context): ?TenantContextInterface
    {
        $previous = $this->tenantContextStore->tryGet();

        if ($context !== null) {
            $this->tenantContextStore->set($context);
        } else {
            $this->tenantContextStore->clear();
        }

        return $previous;
    }
}
