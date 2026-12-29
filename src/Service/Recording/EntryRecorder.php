<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Recording;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntryDefinition;
use Fib\AuditTrail\Service\AuditAction;
use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\ChangeListBuilder;
use Fib\AuditTrail\Service\DefaultSettings;
use Fib\AuditTrail\Service\LabelResolver;
use JsonException;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\DefinitionInstanceRegistry;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Field\PasswordField;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigDefinition;
use Shopware\Core\System\User\UserCollection;
use Throwable;

/**
 * Stores one entry per written row or recorded request. Nothing thrown here reaches what is being recorded.
 *
 * Entries are inserted with DBAL, so they raise no write event of their own.
 *
 * @phpstan-type Entry array{action: string, entity_name: string, entity_id: string, root_entity_name: string,
 *     root_entity_id: string|null, changes: string, fields: string}
 * @phpstan-type LabelledEntry array{action: string, entity_name: string, entity_id: string,
 *     root_entity_name: string, root_entity_id: string|null, changes: string, fields: string, label: string|null}
 */
final class EntryRecorder
{
    /**
     * @param EntityRepository<UserCollection> $userRepository
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly DefinitionInstanceRegistry $registry,
        private readonly EntityTree $tree,
        private readonly AuditTrailSettings $settings,
        private readonly ChangeListBuilder $changeListBuilder,
        private readonly LabelResolver $labelResolver,
        private readonly RootResolver $rootResolver,
        private readonly EntityRepository $userRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function isOwnSetting(WrittenRow $row): bool
    {
        $key = $row->values()['configuration_key'] ?? null;

        return $row->entityName === SystemConfigDefinition::ENTITY_NAME
            && is_string($key)
            && str_starts_with($key, DefaultSettings::PREFIX);
    }

    /**
     * @param list<WrittenRow> $rows
     */
    public function record(array $rows, Actor $actor, Operation $operation): void
    {
        try {
            $entries = $this->entries($rows, $operation);

            if ($entries === []) {
                return;
            }

            $this->store($this->withLabels($entries, $operation), $actor, $operation);
        } catch (Throwable $throwable) {
            if ($this->isRepeated($throwable, $operation)) {
                return;
            }

            $this->logFailure(
                implode(', ', array_unique(array_column($rows, 'entityName'))),
                implode(', ', array_column($rows, 'entityId')),
                $throwable,
            );
        }
    }

    /**
     * An entry about a request instead of a written row: a called route or a login.
     *
     * @param array<mixed>|null $changes
     */
    public function recordRequest(
        AuditAction $action,
        string $routeName,
        ?array $changes,
        Actor $actor,
        Operation $operation,
    ): void {
        try {
            $this->connection->insert(AuditTrailEntryDefinition::ENTITY_NAME, [
                ...$this->commonColumns($actor, $operation),
                'id' => Uuid::randomBytes(),
                'action' => $action->value,
                'route_name' => $routeName,
                'changes' => $changes === null ? null : json_encode($changes, \JSON_THROW_ON_ERROR),
            ]);
        } catch (Throwable $throwable) {
            if (!$this->isRepeated($throwable, $operation)) {
                $this->logRouteFailure($routeName, $throwable);
            }
        }
    }

    public function logRouteFailure(string $routeName, Throwable $throwable): void
    {
        $this->logger->error(
            sprintf('Audit trail entry for route %s could not be recorded', $routeName),
            ['route' => $routeName, 'exception' => $throwable],
        );
    }

    public function logFailure(string $entityName, string $entityId, Throwable $throwable): void
    {
        $this->logger->error(
            sprintf('Audit trail entry for %s %s could not be recorded', $entityName, $entityId),
            ['entity' => $entityName, 'id' => $entityId, 'exception' => $throwable],
        );
    }

    /**
     * @param list<WrittenRow> $rows
     *
     * @return list<Entry>
     */
    private function entries(array $rows, Operation $operation): array
    {
        $written = [];

        foreach ($rows as $row) {
            $written[$row->entityName][$row->entityId] = $row;
        }

        $entries = [];

        foreach ($rows as $row) {
            try {
                $entry = $this->entry($row, $written, $operation);

                if ($entry !== null) {
                    $entries[] = $entry;
                }
            } catch (Throwable $throwable) {
                $this->logFailure($row->entityName, $row->entityId, $throwable);
            }
        }

        return $entries;
    }

    /**
     * @param array<string, array<string, WrittenRow>> $written
     *
     * @return Entry|null null when there is nothing to record
     *
     * @throws Exception
     * @throws JsonException
     */
    private function entry(WrittenRow $row, array $written, Operation $operation): ?array
    {
        $ownSetting = self::isOwnSetting($row);

        if ($row->path === null && !$ownSetting) {
            return null;
        }

        [$rootName, $rootId] = $this->rootResolver->resolve($row, $written, $operation);
        $changes = $this->changes($row, $row->ownId() ?? $rootId ?? '', $rootName, $ownSetting);

        // A create or delete happened even when no column is left to list.
        if ($changes === [] && $row->action === AuditAction::Updated) {
            return null;
        }

        return [
            'action' => $row->action->value,
            'entity_name' => $row->entityName,
            'entity_id' => $row->entityId,
            'root_entity_name' => $rootName,
            'root_entity_id' => $rootId,
            'changes' => json_encode($changes, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION),
            'fields' => implode(' ', $this->changeListBuilder->fieldNames($changes)),
        ];
    }

    /**
     * @return list<array{field: string, old?: mixed, new?: mixed, truncated?: true}>
     *
     * @throws JsonException
     */
    private function changes(WrittenRow $row, string $entityId, string $rootName, bool $ownSetting): array
    {
        $arguments = [
            $row->entityName,
            $entityId,
            $row->action,
            $row->before,
            $row->payload,
            $this->passwordColumns($row->entityName),
        ];

        if ($ownSetting) {
            return $this->changeListBuilder->buildWithValues(...$arguments);
        }

        // Recorded without values passes on from every entity this one belongs to.
        $owner = $this->namesOnlyOwner($this->tree->lineage($row->entityName)) ?? $rootName;

        return $this->changeListBuilder->build(...$arguments, rootEntityName: $owner);
    }

    /**
     * @param list<string> $lineage
     */
    private function namesOnlyOwner(array $lineage): ?string
    {
        $namesOnly = array_intersect($lineage, $this->settings->getNamesOnlyEntities());

        return array_values($namesOnly)[0] ?? null;
    }

    /**
     * @return list<string>
     */
    private function passwordColumns(string $entityName): array
    {
        $columns = [];

        foreach ($this->registry->getByEntityName($entityName)->getFields() as $field) {
            if ($field instanceof PasswordField) {
                $columns[] = $field->getStorageName();
            }
        }

        return $columns;
    }

    /**
     * A label that cannot be read costs the label, not the entry.
     *
     * @param list<Entry> $entries
     *
     * @return list<LabelledEntry>
     */
    private function withLabels(array $entries, Operation $operation): array
    {
        $ids = [];

        foreach ($entries as $entry) {
            if ($entry['root_entity_id'] !== null) {
                $ids[$entry['root_entity_name']][] = $entry['root_entity_id'];
            }
        }

        $labels = [];

        foreach ($ids as $entityName => $rootIds) {
            try {
                $labels[$entityName] = $this->labelResolver->resolve($operation, $entityName, $rootIds);
            } catch (Throwable $throwable) {
                $this->logFailure($entityName, implode(', ', $rootIds), $throwable);
            }
        }

        return array_map(static fn (array $entry): array => [
            ...$entry,
            'label' => $labels[$entry['root_entity_name']][$entry['root_entity_id'] ?? ''] ?? null,
        ], $entries);
    }

    /**
     * @param list<LabelledEntry> $entries
     *
     * @throws Throwable
     */
    private function store(array $entries, Actor $actor, Operation $operation): void
    {
        $common = $this->commonColumns($actor, $operation);

        // One transaction for the lot spares a commit per entry.
        $this->connection->transactional(function (Connection $connection) use ($entries, $common): void {
            foreach ($entries as $entry) {
                $this->insert($connection, $entry, $common);
            }
        });
    }

    /**
     * @return array<string, string|null> the columns that say who, when and in which request
     *
     * @throws Throwable
     */
    private function commonColumns(Actor $actor, Operation $operation): array
    {
        return [
            'operation_id' => $operation->id,
            'user_id' => $actor->userId === null ? null : Uuid::fromHexToBytes($actor->userId),
            'user_name' => $this->userName($actor->userId, $operation),
            'integration_id' => $actor->integrationId === null ? null : Uuid::fromHexToBytes($actor->integrationId),
            'created_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                ->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ];
    }

    /**
     * @param LabelledEntry $entry
     * @param array<string, string|null> $common
     */
    private function insert(Connection $connection, array $entry, array $common): void
    {
        try {
            $rootId = $entry['root_entity_id'] === null ? null : Uuid::fromHexToBytes($entry['root_entity_id']);

            $connection->insert(
                AuditTrailEntryDefinition::ENTITY_NAME,
                [...$entry, ...$common, 'id' => Uuid::randomBytes(), 'root_entity_id' => $rootId],
            );
        } catch (TableNotFoundException $exception) {
            // Fails every entry alike, so it is reported for the lot.
            throw $exception;
        } catch (Throwable $throwable) {
            $this->logFailure($entry['entity_name'], $entry['entity_id'], $throwable);
        }
    }

    /**
     * A missing table is reported once per request, not once per entry.
     */
    private function isRepeated(Throwable $throwable, Operation $operation): bool
    {
        if (!$throwable instanceof TableNotFoundException) {
            return false;
        }

        $repeated = $operation->missingTableLogged;
        $operation->missingTableLogged = true;

        return $repeated;
    }

    private function userName(?string $userId, Operation $operation): ?string
    {
        if ($userId === null) {
            return null;
        }

        if (!array_key_exists($userId, $operation->userNames)) {
            $users = $this->userRepository->search(new Criteria([$userId]), Context::createCLIContext());
            $operation->userNames[$userId] = $users->getEntities()->first()?->getUsername();
        }

        return $operation->userNames[$userId];
    }
}
