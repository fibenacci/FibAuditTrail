<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service;

use Fib\AuditTrail\Service\Recording\Operation;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;

/**
 * The name a person knows a record by.
 */
final class LabelResolver
{
    private const MAX_LENGTH = 255;

    /**
     * Column to property, most telling first.
     */
    private const CANDIDATES = [
        'product_number' => 'productNumber',
        'order_number' => 'orderNumber',
        'customer_number' => 'customerNumber',
        'technical_name' => 'technicalName',
        'name' => 'name',
        'configuration_key' => 'configurationKey',
        'username' => 'username',
    ];

    public function __construct(
        private readonly DefinitionInstanceRegistry $registry,
        private readonly AuditTrailSettings $settings,
    ) {
    }

    /**
     * Reads each record once per operation, so a label read before a delete survives it.
     *
     * @param list<string> $ids hex IDs
     *
     * @return array<string, string|null> by ID
     */
    public function resolve(Operation $operation, string $entityName, array $ids): array
    {
        $known = $operation->labels[$entityName] ?? [];
        $missing = array_values(array_unique(array_diff($ids, array_keys($known))));

        if ($missing !== []) {
            $known += $this->read($entityName, $missing) + array_fill_keys($missing, null);
            $operation->labels[$entityName] = $known;
        }

        return array_intersect_key($known, array_flip($ids));
    }

    /**
     * @param non-empty-list<string> $ids
     *
     * @return array<string, string>
     */
    private function read(string $entityName, array $ids): array
    {
        $fields = $this->registry->getByEntityName($entityName)->getFields();
        $hidden = $this->settings->getNamesOnlyFields();
        $properties = [];

        foreach (self::CANDIDATES as $column => $property) {
            if (!ValueMask::isNamed($column, $hidden) && $fields->get($property) !== null) {
                $properties[] = $property;
            }
        }

        if ($properties === []) {
            return [];
        }

        $criteria = new Criteria($ids);
        $criteria->addFields($properties);

        // A context of its own: the label of a translated name is the one in the system language.
        $entities = $this->registry->getRepository($entityName)->search($criteria, Context::createCLIContext());
        $labels = [];

        foreach ($entities->getEntities() as $entity) {
            $label = $this->firstValue($entity, $properties);

            if ($label !== null) {
                $labels[$entity->getUniqueIdentifier()] = mb_substr($label, 0, self::MAX_LENGTH);
            }
        }

        return $labels;
    }

    /**
     * @param list<string> $properties
     */
    private function firstValue(Entity $entity, array $properties): ?string
    {
        foreach ($properties as $property) {
            $value = $entity->getTranslation($property) ?? $entity->get($property);

            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
