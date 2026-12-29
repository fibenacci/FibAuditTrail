<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Subscriber;

use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\LabelResolver;
use Fib\AuditTrail\Service\Recording\Actor;
use Fib\AuditTrail\Service\Recording\ActorResolver;
use Fib\AuditTrail\Service\Recording\EntityTree;
use Fib\AuditTrail\Service\Recording\EntryRecorder;
use Fib\AuditTrail\Service\Recording\Operation;
use Fib\AuditTrail\Service\Recording\RowCollector;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWriteEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\CascadeDeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\ChangeSetAware;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\DeleteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigDefinition;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Throwable;

/**
 * Records DAL writes: asks for the change sets before the write and stores the entries once it succeeded.
 *
 * @phpstan-import-type Path from EntityTree
 */
final class EntityWriteSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly ActorResolver $actorResolver,
        private readonly AuditTrailSettings $settings,
        private readonly EntityTree $tree,
        private readonly LabelResolver $labelResolver,
        private readonly RowCollector $rowCollector,
        private readonly EntryRecorder $recorder,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [EntityWriteEvent::class => 'onWrite'];
    }

    public function onWrite(EntityWriteEvent $event): void
    {
        try {
            $this->track($event);
        } catch (Throwable $throwable) {
            $this->logFailure($event->getCommands(), $throwable);
        }
    }

    private function track(EntityWriteEvent $event): void
    {
        $actor = $this->actorResolver->resolve($event->getContext());

        if ($actor === null) {
            return;
        }

        [$commands, $paths] = $this->recordedCommands($event->getCommands(), $actor);

        if ($commands === []) {
            return;
        }

        $operation = $this->actorResolver->operation();

        foreach ($commands as $command) {
            if ($command instanceof ChangeSetAware) {
                $command->requestChangeSet();
            }
        }

        $this->readLabelsOfDeletedRoots($commands, $paths, $operation);

        $event->addSuccess(function () use ($commands, $paths, $actor, $operation): void {
            try {
                $this->recorder->record($this->rowCollector->collect($commands, $paths), $actor, $operation);
            } catch (Throwable $throwable) {
                $this->logFailure($commands, $throwable);
            }
        });
    }

    /**
     * @param array<WriteCommand> $commands
     *
     * @return array{list<WriteCommand>, array<string, Path|null>} the commands and the path per entity
     */
    private function recordedCommands(array $commands, Actor $actor): array
    {
        $recorded = $actor->selected ? $this->settings->getRecordedEntities() : [];
        $deleted = $this->deletedEntities($commands);
        $tracked = [];
        $paths = [];

        foreach ($commands as $command) {
            if ($this->isDraft($command)) {
                continue;
            }

            $entityName = $command->getEntityName();

            // Null is a result worth keeping, so not `??=`.
            if (!array_key_exists($entityName, $paths)) {
                $paths[$entityName] = $this->pathOf($entityName, $recorded);
            }

            if ($this->isTracked($command, $paths[$entityName], $deleted)) {
                $tracked[] = $command;
            }
        }

        return [$tracked, $paths];
    }

    /**
     * @param array<WriteCommand> $commands
     *
     * @return list<string>
     */
    private function deletedEntities(array $commands): array
    {
        $deletes = array_filter(
            $commands,
            static fn (WriteCommand $command): bool => $command instanceof DeleteCommand
                && !$command instanceof CascadeDeleteCommand,
        );

        return array_values(array_unique(array_map(
            static fn (WriteCommand $command): string => $command->getEntityName(),
            $deletes,
        )));
    }

    /**
     * @param list<string> $recorded
     *
     * @return Path|null
     */
    private function pathOf(string $entityName, array $recorded): ?array
    {
        return $recorded === [] ? null : $this->tree->recordedPath($entityName, $recorded);
    }

    /**
     * Settings are followed regardless of the list: whether a row is one of this plugin's shows later.
     * A cascade is no write of its own; it counts when the database removes the row with a deleted record.
     *
     * @param Path|null $path
     * @param list<string> $deleted
     */
    private function isTracked(WriteCommand $command, ?array $path, array $deleted): bool
    {
        if ($command instanceof CascadeDeleteCommand) {
            return $path !== null && $this->tree->isRemovedWith($path, $deleted);
        }

        return $path !== null || $command->getEntityName() === SystemConfigDefinition::ENTITY_NAME;
    }

    /**
     * A draft version is not the shop's data yet; merging it writes the live rows.
     */
    private function isDraft(WriteCommand $command): bool
    {
        foreach ($command->getPrimaryKey() as $column => $value) {
            if (str_ends_with($column, 'version_id') && $value !== Uuid::fromHexToBytes(Defaults::LIVE_VERSION)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<WriteCommand> $commands
     * @param array<string, Path|null> $paths
     */
    private function readLabelsOfDeletedRoots(array $commands, array $paths, Operation $operation): void
    {
        $ids = [];

        foreach ($commands as $command) {
            $entityName = $command->getEntityName();
            $id = $this->tree->readableKey($command)['id'] ?? null;
            $path = $paths[$entityName] ?? null;
            $isRoot = $path === null || count($path) === 1;

            if ($command instanceof DeleteCommand && $isRoot && is_string($id)) {
                $ids[$entityName][] = $id;
            }
        }

        foreach ($ids as $entityName => $rootIds) {
            try {
                $this->labelResolver->resolve($operation, $entityName, $rootIds);
            } catch (Throwable $throwable) {
                // Costs the label, not the entries.
                $this->recorder->logFailure($entityName, implode(', ', $rootIds), $throwable);
            }
        }
    }

    /**
     * @param array<WriteCommand> $commands
     */
    private function logFailure(array $commands, Throwable $throwable): void
    {
        $names = [];
        $ids = [];

        foreach ($commands as $command) {
            $names[] = $command->getEntityName();
            // Not the tree: this also reports the failures of the tree itself.
            $ids[] = implode('-', array_map(
                static fn (string $value): string => strlen($value) === 16 ? Uuid::fromBytesToHex($value) : $value,
                $command->getPrimaryKey(),
            ));
        }

        $this->recorder->logFailure(implode(', ', array_unique($names)), implode(', ', $ids), $throwable);
    }
}
