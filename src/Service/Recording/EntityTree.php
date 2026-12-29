<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Recording;

use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Field;
use Shopware\Core\Framework\DataAbstractionLayer\Field\FkField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\ReferenceVersionField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;
use Shopware\Core\Framework\DataAbstractionLayer\Field\VersionField;
use Shopware\Core\Framework\DataAbstractionLayer\MappingEntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Where an entity belongs, read from the definitions: translations and child entities follow their DAL
 * parent, assignments every entity they have a foreign key to.
 *
 * A path leads from an entity to its root. `parentColumn` is the column of a step that holds the ID of
 * the next one, null for the root.
 *
 * @phpstan-type Path non-empty-list<array{entity: string, parentColumn: string|null}>
 */
final class EntityTree
{
    /**
     * The administration's own state, and the trail itself. Not configurable.
     */
    public const NEVER_RECORDED = ['user_config', 'notification', 'fib_audit_trail_entry'];

    /**
     * Rebuilt by the shop from the record itself, so their removal says nothing.
     */
    private const DERIVED = ['product_search_keyword'];

    public function __construct(private readonly DefinitionInstanceRegistry $registry)
    {
    }

    /**
     * The first path on which the entity or one it belongs to is listed.
     *
     * @param list<string> $recorded
     *
     * @return Path|null
     */
    public function recordedPath(string $entityName, array $recorded): ?array
    {
        if (in_array($entityName, self::NEVER_RECORDED, true)) {
            return null;
        }

        foreach ($this->paths($entityName) as $path) {
            if (array_intersect(array_column($path, 'entity'), $recorded) !== []) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Whether a row the database removes by cascade goes down with one of the deleted records: its
     * translations and child entities, or records of the same entity below it. Assignments are left out,
     * their number grows with the catalogue rather than with the record.
     *
     * @param Path $path
     * @param list<string> $deleted entities the write deletes itself
     */
    public function isRemovedWith(array $path, array $deleted): bool
    {
        $entityName = $path[0]['entity'];

        return !in_array($entityName, self::DERIVED, true)
            && !$this->registry->getByEntityName($entityName) instanceof MappingEntityDefinition
            && array_intersect(array_column($path, 'entity'), $deleted) !== [];
    }

    /**
     * The primary key in readable form, without version columns. The command's own decoded key leaves
     * the IDs of foreign key columns binary.
     *
     * @return array<string, string> by property name
     */
    public function readableKey(WriteCommand $command): array
    {
        $key = [];

        foreach ($this->registry->getByEntityName($command->getEntityName())->getPrimaryKeys() as $field) {
            if (!$field instanceof StorageAware || $this->isVersion($field)) {
                continue;
            }

            $value = $command->getPrimaryKey()[$field->getStorageName()] ?? null;

            if ($value !== null) {
                $key[$field->getPropertyName()] = $this->readableValue($field, $value);
            }
        }

        return $key;
    }

    private function isVersion(Field $field): bool
    {
        return $field instanceof VersionField || $field instanceof ReferenceVersionField;
    }

    private function readableValue(Field $field, string $value): string
    {
        $isId = ($field instanceof IdField || $field instanceof FkField) && strlen($value) === 16;

        return $isId ? Uuid::fromBytesToHex($value) : $value;
    }

    /**
     * The entity itself and every entity it belongs to.
     *
     * @return list<string>
     */
    public function lineage(string $entityName): array
    {
        $entities = [];

        foreach ($this->paths($entityName) as $path) {
            $entities = [...$entities, ...array_column($path, 'entity')];
        }

        return array_values(array_unique($entities));
    }

    /**
     * @return non-empty-list<Path>
     */
    private function paths(string $entityName): array
    {
        $definition = $this->registry->getByEntityName($entityName);

        if (!$definition instanceof MappingEntityDefinition) {
            return [$this->parentPath($definition)];
        }

        $paths = [];

        foreach ($definition->getFields() as $field) {
            if (!$field instanceof FkField || $field instanceof ReferenceVersionField) {
                continue;
            }

            $paths[] = [
                ['entity' => $entityName, 'parentColumn' => $field->getStorageName()],
                ...$this->parentPath($field->getReferenceDefinition()),
            ];
        }

        return $paths === [] ? [[['entity' => $entityName, 'parentColumn' => null]]] : $paths;
    }

    /**
     * @return Path
     */
    private function parentPath(EntityDefinition $definition): array
    {
        $path = [];
        $seen = [];

        while (true) {
            $entityName = $definition->getEntityName();
            $seen[] = $entityName;
            $parent = $definition->getParentDefinition();
            $column = $parent === null ? null : $this->columnReferencing($definition, $parent->getEntityName());

            if ($parent === null || $column === null || in_array($parent->getEntityName(), $seen, true)) {
                $path[] = ['entity' => $entityName, 'parentColumn' => null];

                return $path;
            }

            $path[] = ['entity' => $entityName, 'parentColumn' => $column];
            $definition = $parent;
        }
    }

    private function columnReferencing(EntityDefinition $definition, string $entityName): ?string
    {
        foreach ($definition->getFields() as $field) {
            if (!$field instanceof FkField || $field instanceof ReferenceVersionField) {
                continue;
            }

            if ($field->getReferenceDefinition()->getEntityName() === $entityName) {
                return $field->getStorageName();
            }
        }

        return null;
    }
}
