<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Application\Service;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Attribute\SatisfiesServiceContract;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Lifecycle\TestStateResetRegistry;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Tenant\TenancyBootstrapperFactoryInterface;
use Semitexa\Core\Tenant\TenancyBootstrapperInterface;
use Semitexa\Tenancy\Domain\Contract\TenantRepositoryInterface;

/**
 * Core asks this factory for a bootstrapper on every request
 * (Application::__construct). A TenancyBootstrapper is immutable once built:
 * its resolver/strategies are derived from the environment, which does not
 * change inside a running worker, and its only collaborators are the
 * worker-scoped context store, event dispatcher, class discovery and tenant
 * repository (a host's own one is asked per request, not copied). So the
 * factory builds it once and hands the same instance back for as long as the
 * collaborators it was built from are the ones the container returns —
 * instead of re-scanning getenv() and re-wiring the chain per request.
 *
 * The memo lives on this (container-managed) factory instance, not in static
 * state: a fresh container — e.g. a test that changed TENANT_* env vars and
 * boots a new one — gets a fresh factory and re-reads the environment.
 *
 * Tests that keep the process-wide container but change TENANT_* env vars
 * between cases rely on {@see TestStateResetRegistry::resetAllForTesting()}
 * to drop the memo, so an Application booted by an earlier test does not
 * hand its stale tenant repository to a later one.
 */
#[SatisfiesServiceContract(of: TenancyBootstrapperFactoryInterface::class)]
final class TenancyBootstrapperFactory implements TenancyBootstrapperFactoryInterface
{
    private ?TenancyBootstrapper $built = null;

    /** @var array{0: TenantContextStoreInterface, 1: ?EventDispatcherInterface, 2: ?ClassDiscovery, 3: ?TenantRepositoryInterface}|null */
    private ?array $builtFrom = null;

    public function create(ContainerInterface $container): TenancyBootstrapperInterface
    {
        $classDiscovery = $container->has(ClassDiscovery::class)
            ? $container->get(ClassDiscovery::class)
            : null;

        $events = $container->has(EventDispatcherInterface::class)
            ? $container->get(EventDispatcherInterface::class)
            : null;

        $repository = $container->has(TenantRepositoryInterface::class)
            ? $container->get(TenantRepositoryInterface::class)
            : null;

        /** @var TenantContextStoreInterface $tenantContextStore */
        $tenantContextStore = $container->get(TenantContextStoreInterface::class);

        /** @var ClassDiscovery|null $classDiscovery */
        /** @var EventDispatcherInterface|null $events */
        /** @var TenantRepositoryInterface|null $repository */
        $from = [$tenantContextStore, $events, $classDiscovery, $repository];
        if ($this->built !== null && $this->builtFrom !== null
            && $this->builtFrom[0] === $from[0]
            && $this->builtFrom[1] === $from[1]
            && $this->builtFrom[2] === $from[2]
            && $this->builtFrom[3] === $from[3]
        ) {
            return $this->built;
        }

        $bootstrapper = new TenancyBootstrapper(
            tenantContextStore: $tenantContextStore,
            classDiscovery: $classDiscovery,
            events: $events,
            repository: $repository,
        );
        $this->built = $bootstrapper;
        $this->builtFrom = $from;

        $self = \WeakReference::create($this);
        // One key per factory instance: the registry replaces a callback
        // registered under the same name, so a shared key would reset only
        // the last factory and leave an earlier one's stale memo in place.
        TestStateResetRegistry::register(
            self::class . '#' . spl_object_id($this),
            static function () use ($self): void {
                $factory = $self->get();
                if ($factory !== null) {
                    $factory->built = null;
                    $factory->builtFrom = null;
                }
            },
        );

        return $bootstrapper;
    }
}
