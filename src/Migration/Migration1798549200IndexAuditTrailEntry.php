<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Indexes for the grouped entries list and the entity filter.
 */
final class Migration1798549200IndexAuditTrailEntry extends MigrationStep
{
    private const TABLE = 'fib_audit_trail_entry';

    public function getCreationTimestamp(): int
    {
        return 1798549200;
    }

    public function update(Connection $connection): void
    {
        $changes = [];

        if (!$this->indexExists($connection, self::TABLE, 'idx.fib_audit_trail_entry.operation_root')) {
            $changes[] = <<<'SQL'
                ADD KEY `idx.fib_audit_trail_entry.operation_root`
                    (`operation_id`, `root_entity_name`, `root_entity_id`, `created_at`, `entity_name`)
            SQL;
        }

        if (!$this->indexExists($connection, self::TABLE, 'idx.fib_audit_trail_entry.entity_name')) {
            $changes[] = 'ADD KEY `idx.fib_audit_trail_entry.entity_name` (`entity_name`)';
        }

        // A leftmost prefix of the grouping index.
        if ($this->indexExists($connection, self::TABLE, 'idx.fib_audit_trail_entry.operation_id')) {
            $changes[] = 'DROP KEY `idx.fib_audit_trail_entry.operation_id`';
        }

        // One statement, so the table is never left without an index on `operation_id`.
        if ($changes !== []) {
            $connection->executeStatement(sprintf('ALTER TABLE `%s` %s', self::TABLE, implode(', ', $changes)));
        }
    }
}
