<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Fib\AuditTrail\Service\AuditAction;
use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\DefaultSettings;
use Fib\AuditTrail\Service\LabelResolver;
use Fib\AuditTrail\Service\Recording\Actor;
use Fib\AuditTrail\Service\Recording\ActorResolver;
use Fib\AuditTrail\Service\Recording\EntryRecorder;
use Fib\AuditTrail\Service\Recording\Operation;
use Fib\AuditTrail\Service\Recording\WrittenRow;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\Event\BeforeSystemConfigMultipleChangedEvent;
use Shopware\Core\System\SystemConfig\Event\SystemConfigMultipleChangedEvent;
use Shopware\Core\System\SystemConfig\SystemConfigDefinition;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Records settings changes. The administration saves them through SystemConfigService, which writes past
 * the DAL, so no write event exists and the stored rows are compared before and after.
 *
 * A call that fails halfway has stored some keys and announces nothing, so what it left pending is compared
 * when the request ends.
 *
 * @phpstan-type Pending array{actor: Actor, operation: Operation, recorded: bool, keys: non-empty-list<string>,
 *     config: array<mixed>, salesChannelId: string|null, before: array<string, array<string, mixed>>}
 */
final class SystemConfigSubscriber implements EventSubscriberInterface, ResetInterface
{
    /**
     * @var list<Pending>
     */
    private array $pending = [];

    public function __construct(
        private readonly ActorResolver $actorResolver,
        private readonly AuditTrailSettings $settings,
        private readonly LabelResolver $labelResolver,
        private readonly EntryRecorder $recorder,
        private readonly Connection $connection,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Last, so the keys are the ones other subscribers leave.
            BeforeSystemConfigMultipleChangedEvent::class => ['beforeChange', -2048],
            SystemConfigMultipleChangedEvent::class => 'afterChange',
            KernelEvents::FINISH_REQUEST => 'onFinishRequest',
        ];
    }

    public function beforeChange(BeforeSystemConfigMultipleChangedEvent $event): void
    {
        $keys = array_map(trim(...), array_keys($event->getConfig()));

        try {
            $context = $this->actorResolver->requestContext();
            $actor = $context === null ? null : $this->actorResolver->resolve($context);

            if ($actor === null) {
                return;
            }

            // Decided before the write, which may change the list itself.
            $recorded = $actor->selected
                && in_array(SystemConfigDefinition::ENTITY_NAME, $this->settings->getRecordedEntities(), true);

            if (!$recorded) {
                $keys = array_filter(
                    $keys,
                    static fn (string $key): bool => str_starts_with($key, DefaultSettings::PREFIX),
                );
            }

            $keys = array_values($keys);

            if ($keys === []) {
                return;
            }

            $operation = $this->actorResolver->operation();
            $salesChannelId = $event->getSalesChannelId();
            $before = $this->stored($keys, $salesChannelId);

            // A removed setting has to be named before it is gone.
            $ids = array_keys($before);

            if ($ids !== []) {
                $this->labelResolver->resolve($operation, SystemConfigDefinition::ENTITY_NAME, $ids);
            }

            $this->pending[] = [
                'actor' => $actor,
                'operation' => $operation,
                'recorded' => $recorded,
                'keys' => $keys,
                'config' => $event->getConfig(),
                'salesChannelId' => $salesChannelId,
                'before' => $before,
            ];
        } catch (Throwable $throwable) {
            $this->recorder->logFailure(SystemConfigDefinition::ENTITY_NAME, implode(', ', $keys), $throwable);
        }
    }

    public function afterChange(SystemConfigMultipleChangedEvent $event): void
    {
        // Matched by content: the call may not be tracked, while a failed one is still pending.
        foreach (array_reverse($this->pending, true) as $index => $change) {
            if ($change['config'] === $event->getConfig()
                && $change['salesChannelId'] === $event->getSalesChannelId()
            ) {
                array_splice($this->pending, $index, 1);
                $this->record($change);

                return;
            }
        }
    }

    public function onFinishRequest(FinishRequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        foreach (array_splice($this->pending, 0) as $change) {
            $this->record($change);
        }
    }

    public function reset(): void
    {
        $this->pending = [];
    }

    /**
     * @param Pending $change
     */
    private function record(array $change): void
    {
        try {
            $after = $this->stored($change['keys'], $change['salesChannelId']);
            $rows = [];

            foreach (array_keys($change['before'] + $after) as $id) {
                $rows[] = $this->row(
                    $id,
                    $change['before'][$id] ?? [],
                    $after[$id] ?? [],
                    $change['recorded'],
                );
            }

            $this->recorder->record($rows, $change['actor'], $change['operation']);
        } catch (Throwable $throwable) {
            $this->recorder->logFailure(
                SystemConfigDefinition::ENTITY_NAME,
                implode(', ', $change['keys']),
                $throwable,
            );
        }
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function row(string $id, array $before, array $after, bool $recorded): WrittenRow
    {
        [$action, $payload] = match (true) {
            $before === [] => [
                AuditAction::Created,
                array_filter($after, static fn (mixed $value): bool => $value !== null),
            ],
            $after === [] => [AuditAction::Deleted, []],
            default => [AuditAction::Updated, $after],
        };

        return new WrittenRow(
            SystemConfigDefinition::ENTITY_NAME,
            ['id' => Uuid::fromHexToBytes($id)],
            $id,
            $action,
            $before,
            $payload,
            $recorded ? [['entity' => SystemConfigDefinition::ENTITY_NAME, 'parentColumn' => null]] : null,
        );
    }

    /**
     * Raw SQL like the writer itself: the values as stored, by row ID.
     *
     * @param non-empty-list<string> $keys
     *
     * @return array<string, array<string, mixed>>
     */
    private function stored(array $keys, ?string $salesChannelId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT `id`, `configuration_key`, `configuration_value`, `sales_channel_id`
                FROM `system_config`
                WHERE `configuration_key` IN (:keys) AND `sales_channel_id` <=> :salesChannelId
            SQL,
            [
                'keys' => $keys,
                'salesChannelId' => $salesChannelId === null ? null : Uuid::fromHexToBytes($salesChannelId),
            ],
            ['keys' => ArrayParameterType::STRING],
        );
        $stored = [];

        foreach ($rows as $row) {
            /** @var string $id */
            $id = $row['id'];
            $stored[Uuid::fromBytesToHex($id)] = $row;
        }

        return $stored;
    }
}
