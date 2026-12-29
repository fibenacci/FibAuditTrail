<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Settings;

use Fib\AuditTrail\Service\Recording\EntityTree;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityTranslationDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\PlatformRequest;
use Symfony\Component\Routing\RouterInterface;

/**
 * What the lists of the settings can be chosen from, read from what the shop knows.
 */
final class SettingsOptions
{
    private const ROUTE_PREFIXES = ['api.action.', 'api.extension.'];

    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly RouterInterface $router,
    ) {
    }

    /**
     * Translations and assignments come with the entity they belong to.
     *
     * @return list<string>
     */
    public function entities(): array
    {
        $names = [];

        foreach ($this->registry->getDefinitions() as $definition) {
            if ($definition instanceof EntityTranslationDefinition || $definition instanceof MappingEntityDefinition) {
                continue;
            }

            // Some plugins declare a translation table as a plain entity.
            if (str_ends_with($definition->getEntityName(), '_translation')) {
                continue;
            }

            $names[] = $definition->getEntityName();
        }

        $names = array_values(array_unique(array_diff($names, EntityTree::NEVER_RECORDED)));
        sort($names);

        return $names;
    }

    /**
     * @return list<string> names of the Admin API action routes
     */
    public function routes(): array
    {
        $names = [];

        foreach ($this->router->getRouteCollection()->all() as $name => $route) {
            $scopes = (array) $route->getDefault(PlatformRequest::ATTRIBUTE_ROUTE_SCOPE);

            if (in_array('api', $scopes, true) && $this->isActionRoute($name)) {
                $names[] = $name;
            }
        }

        sort($names);

        return $names;
    }

    private function isActionRoute(string $name): bool
    {
        foreach (self::ROUTE_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
