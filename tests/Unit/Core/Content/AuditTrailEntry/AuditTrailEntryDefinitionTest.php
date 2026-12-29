<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Unit\Core\Content\AuditTrailEntry;

use Doctrine\DBAL\Connection;
use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntryDefinition;
use Fib\AuditTrail\Migration\Migration1798534800CreateAuditTrailEntry;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityProtection\WriteProtection;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StorageAware;

/**
 * An entry an administration user can rewrite is worthless.
 */
final class AuditTrailEntryDefinitionTest extends TestCase
{
    public function testMigrationCreatesExactlyTheDefinedColumns(): void
    {
        $definition = new AuditTrailEntryDefinition();
        $definition->compile($this->createMock(DefinitionInstanceRegistry::class));
        $fields = [];

        foreach ($definition->getFields() as $field) {
            if ($field instanceof StorageAware) {
                $fields[] = $field->getStorageName();
            }
        }

        $sql = '';
        $connection = $this->createMock(Connection::class);
        $connection->method('executeStatement')->willReturnCallback(static function (string $statement) use (&$sql): int {
            $sql .= $statement;

            return 0;
        });
        (new Migration1798534800CreateAuditTrailEntry())->update($connection);
        preg_match_all('/^\s*`(\w+)` [A-Z]/m', $sql, $matches);

        self::assertEqualsCanonicalizing($fields, $matches[1]);
    }

    public function testOnlySystemScopeMayWrite(): void
    {
        $protection = (new AuditTrailEntryDefinition())->getProtections()->get(WriteProtection::class);

        self::assertInstanceOf(WriteProtection::class, $protection);
        self::assertSame([Context::SYSTEM_SCOPE], $protection->getAllowedScopes());
    }
}
