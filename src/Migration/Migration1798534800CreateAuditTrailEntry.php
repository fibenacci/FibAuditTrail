<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

final class Migration1798534800CreateAuditTrailEntry extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798534800;
    }

    public function update(Connection $connection): void
    {
        // No foreign keys to user or integration: entries must survive their deletion.
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS `fib_audit_trail_entry` (
                `id` BINARY(16) NOT NULL,
                `action` VARCHAR(255) NOT NULL,
                `entity_name` VARCHAR(255) NULL,
                `entity_id` VARCHAR(255) NULL,
                `root_entity_name` VARCHAR(255) NULL,
                `root_entity_id` BINARY(16) NULL,
                `label` VARCHAR(255) NULL,
                `operation_id` BINARY(16) NULL,
                `route_name` VARCHAR(255) NULL,
                `user_id` BINARY(16) NULL,
                `user_name` VARCHAR(255) NULL,
                `integration_id` BINARY(16) NULL,
                `changes` JSON NULL,
                `fields` TEXT NULL,
                `created_at` DATETIME(3) NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx.fib_audit_trail_entry.root` (`root_entity_name`, `root_entity_id`, `created_at`),
                KEY `idx.fib_audit_trail_entry.user` (`user_id`, `created_at`),
                KEY `idx.fib_audit_trail_entry.entity_id` (`entity_id`),
                KEY `idx.fib_audit_trail_entry.operation_id` (`operation_id`),
                KEY `idx.fib_audit_trail_entry.label` (`label`),
                KEY `idx.fib_audit_trail_entry.created_at` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
        SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
