<?php

declare(strict_types=1);

namespace Semitexa\Tenancy\Application\Service\Resolver;

use Semitexa\Tenancy\Domain\Contract\TenantResolverInterface;

use Semitexa\Core\Request;
use Semitexa\Core\Tenant\Layer\OrganizationValue;
use Semitexa\Tenancy\Context\TenantContext;
use Semitexa\Tenancy\Domain\Model\LayerDefinition;

/**
 * Resolves tenant context by running each layer's strategy and building
 * a multilayer TenantContext. Used when TenancyLayersProvider(s) are present.
 *
 * Two definitions may be of one layer: the first that names a value decides, and the ones after it are not asked.
 * An empty name and "default" are how a context says that there is no tenant, so they decide only when nobody names one.
 */
final class MultilayerTenantResolver implements TenantResolverInterface
{
    /** @param LayerDefinition[] $layerDefinitions */
    public function __construct(
        private readonly array $layerDefinitions,
    ) {}

    public function resolve(Request $request): TenantContext
    {
        $layers = [];
        $none = [];

        foreach ($this->layerDefinitions as $definition) {
            $strategy = $definition->strategy;
            $layer = $definition->layer->id();
            if (isset($layers[$layer]) || !method_exists($strategy, 'resolve')) {
                continue;
            }

            $value = $strategy->resolve($request);
            if ($value instanceof OrganizationValue && in_array(trim($value->rawValue()), ['', 'default'], true)) {
                $none[$layer] = $value;
            } elseif ($value !== null) {
                $layers[$layer] = $value;
            }
        }
        $layers += $none;

        if ($layers === []) {
            return TenantContext::default();
        }

        return new TenantContext(...array_values($layers));
    }
}
