<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Recording;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Shopware\Core\Framework\DataAbstractionLayer\Dbal\EntityDefinitionQueryHelper;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Follows the path of a written row up to the record it belongs to.
 */
final class RootResolver
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param array<string, array<string, WrittenRow>> $written rows of the same write by entity name and ID
     *
     * @return array{string, string|null} name and hex ID of the root
     *
     * @throws Exception
     */
    public function resolve(WrittenRow $row, array $written, Operation $operation): array
    {
        $path = $row->path ?? [['entity' => $row->entityName, 'parentColumn' => null]];
        $values = $row->values();
        $last = count($path) - 1;

        for ($step = 0; $step < $last; ++$step) {
            $binaryId = $values[(string) $path[$step]['parentColumn']] ?? null;

            // Without a parent the row is all there is to point at.
            if (!is_string($binaryId) || strlen($binaryId) !== 16) {
                break;
            }

            $id = Uuid::fromBytesToHex($binaryId);

            if ($step === $last - 1) {
                return [$path[$last]['entity'], $id];
            }

            $next = $path[$step + 1];
            $values = isset($written[$next['entity']][$id])
                ? $written[$next['entity']][$id]->values()
                : $this->parentOf($next['entity'], (string) $next['parentColumn'], $binaryId, $operation);
        }

        return [$row->entityName, $row->ownId()];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws Exception
     */
    private function parentOf(string $entityName, string $column, string $id, Operation $operation): array
    {
        $cacheKey = $entityName . ':' . Uuid::fromBytesToHex($id);

        // Raw SQL: one column of a row whose entity is only known at runtime.
        return $operation->parents[$cacheKey] ??= [
            $column => $this->connection->fetchOne(
                sprintf(
                    'SELECT %s FROM %s WHERE `id` = :id LIMIT 1',
                    EntityDefinitionQueryHelper::escape($column),
                    EntityDefinitionQueryHelper::escape($entityName),
                ),
                ['id' => $id],
            ),
        ];
    }
}
