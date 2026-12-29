<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Recording;

use Fib\AuditTrail\Service\AuditAction;
use JsonException;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\CascadeDeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\ChangeSetAware;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\InsertCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\JsonUpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;

/**
 * Merges the commands of a write into one row each: a single write can insert and then update the same row.
 *
 * @phpstan-import-type Path from EntityTree
 */
final class RowCollector
{
    public function __construct(private readonly EntityTree $tree)
    {
    }

    /**
     * @param list<WriteCommand> $commands
     * @param array<string, Path|null> $paths by entity name
     *
     * @return list<WrittenRow>
     *
     * @throws JsonException
     */
    public function collect(array $commands, array $paths): array
    {
        $rows = [];

        foreach ($commands as $command) {
            // Invalid commands are not executed; of the database cascades only those with a stored row count.
            $executed = $command instanceof CascadeDeleteCommand
                ? (bool) $command->getChangeSet()?->getBefore(null)
                : $command->isValid();

            if (!$executed || $command->isFailed()) {
                continue;
            }

            $primaryKey = $command->getPrimaryKey();
            ksort($primaryKey);
            $key = $command->getEntityName() . "\0" . implode("\0", $primaryKey);

            $row = $rows[$key] ??= new WrittenRow(
                $command->getEntityName(),
                $primaryKey,
                implode('-', $this->tree->readableKey($command)),
                AuditAction::Updated,
                [],
                [],
                $paths[$command->getEntityName()] ?? null,
            );

            $this->apply($command, $row);
        }

        return array_values($rows);
    }

    /**
     * @throws JsonException
     */
    private function apply(WriteCommand $command, WrittenRow $row): void
    {
        if ($command instanceof ChangeSetAware) {
            /** @var array<string, mixed> $before */
            $before = $command->getChangeSet()?->getBefore(null) ?? [];
            $row->before += $before;
        }

        if ($command instanceof DeleteCommand) {
            $row->action = AuditAction::Deleted;
            $row->payload = [];

            return;
        }

        if ($command instanceof InsertCommand) {
            $row->action = AuditAction::Created;
        }

        if ($command instanceof JsonUpdateCommand) {
            $this->applyJsonUpdate($command, $row);

            return;
        }

        $row->payload = [...$row->payload, ...$command->getPayload()];
    }

    /**
     * A partial JSON update is keyed by JSON keys, not by columns.
     *
     * @throws JsonException
     */
    private function applyJsonUpdate(JsonUpdateCommand $command, WrittenRow $row): void
    {
        $column = $command->getStorageName();
        $stored = $row->payload[$column] ?? $row->before[$column] ?? null;
        $document = is_string($stored) ? json_decode($stored, true, 512, \JSON_THROW_ON_ERROR) : $stored;
        $update = json_encode($command->getPayload(), \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);

        $row->payload[$column] = [
            ...(array) $document,
            ...(array) json_decode($update, true, 512, \JSON_THROW_ON_ERROR),
        ];
    }
}
