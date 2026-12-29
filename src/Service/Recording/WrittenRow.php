<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Recording;

use Fib\AuditTrail\Service\AuditAction;
use Fib\AuditTrail\Service\DefaultSettings;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigDefinition;

/**
 * One written row by column name, IDs binary as the database holds them.
 *
 * @phpstan-import-type Path from EntityTree
 */
final class WrittenRow
{
    /**
     * @param array<string, string> $primaryKey
     * @param string $entityId hex ID, or the joined key parts
     * @param array<string, mixed> $before stored row, empty for a create
     * @param array<string, mixed> $payload written values, empty for a delete
     * @param Path|null $path null when the entity is not on the list of recorded entities
     */
    public function __construct(
        public readonly string $entityName,
        public readonly array $primaryKey,
        public readonly string $entityId,
        public AuditAction $action,
        public array $before,
        public array $payload,
        public readonly ?array $path,
    ) {
    }

    /**
     * The row as it is after the write, or as it was for a delete.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        return [...$this->before, ...$this->payload, ...$this->primaryKey];
    }

    /**
     * The key of this plugin's setting the row holds, or held before a rename. Null for any other row.
     */
    public function ownSettingKey(): ?string
    {
        if ($this->entityName !== SystemConfigDefinition::ENTITY_NAME) {
            return null;
        }

        foreach ([$this->values(), $this->before] as $values) {
            $key = $values['configuration_key'] ?? null;

            if (is_string($key) && str_starts_with($key, DefaultSettings::PREFIX)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * The hex ID of a row with a single UUID key.
     */
    public function ownId(): ?string
    {
        return Uuid::isValid($this->entityId) ? $this->entityId : null;
    }
}
