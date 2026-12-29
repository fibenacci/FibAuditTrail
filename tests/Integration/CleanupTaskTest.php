<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntryEntity;
use Fib\AuditTrail\ScheduledTask\CleanupTask;
use Fib\AuditTrail\ScheduledTask\CleanupTaskHandler;
use Fib\AuditTrail\Service\DefaultSettings;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Registry\TaskRegistry;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Pins the retention period. A regression either deletes the trail or lets the table grow without bound.
 */
final class CleanupTaskTest extends IntegrationTestCase
{
    public function testExpiredEntriesAreDeleted(): void
    {
        $expired = $this->entryOfAge(91);
        $kept = $this->entryOfAge(89);
        $this->setting('retentionDays', 90);

        self::service(TaskRegistry::class)->registerTasks();

        $tasks = $this->repository('scheduled_task')->search(
            (new Criteria())->addFilter(new EqualsFilter('name', CleanupTask::getTaskName())),
            Context::createDefaultContext(),
        );

        self::assertSame(1, $tasks->getTotal());

        self::service(CleanupTaskHandler::class)->run();

        self::assertSame([], $this->entries('id', $expired));
        self::assertCount(1, $this->entries('id', $kept));
    }

    public function testZeroKeepsEverything(): void
    {
        $old = $this->entryOfAge(4000);
        $this->setting('retentionDays', 0);

        self::service(CleanupTaskHandler::class)->run();

        self::assertCount(1, $this->entries('id', $old));
    }

    public function testOwnSettingsEntriesNeverExpire(): void
    {
        $own = DefaultSettings::PREFIX . 'probe';
        // Neither the retention period nor this list may let the trail of the settings go.
        $this->setting('namesOnlyFields', ['configuration_key']);
        $this->setting('retentionDays', 90);
        $this->createUser();
        $this->startAdminRequest('api.action.core.save.system-config');
        self::service(RequestStack::class)->getMainRequest()?->attributes->set(
            PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT,
            Context::createCLIContext(new AdminApiSource($this->userId)),
        );
        $config = self::service(SystemConfigService::class);

        foreach ([$own, 'Acme.config.probe'] as $key) {
            $config->set($key, 1);
            $config->set($key, 2);
            $config->delete($key);
        }

        self::assertCount(6, $this->entries('entityName', 'system_config'));
        // Only entity and key together mark a setting of the trail.
        $others = [
            $this->entryOfAge(91, ['entity_name' => 'product', 'label' => $own]),
            $this->entryOfAge(91, ['entity_name' => 'system_config']),
        ];
        self::service(Connection::class)->executeStatement(
            'UPDATE `fib_audit_trail_entry` SET `created_at` = :old',
            ['old' => '2001-01-01 00:00:00.000'],
        );

        self::service(CleanupTaskHandler::class)->run();

        $kept = $this->entries('entityName', 'system_config');
        $actions = array_map(static fn (AuditTrailEntryEntity $entry): string => $entry->getAction(), $kept);
        sort($actions);

        self::assertSame(['created', 'deleted', 'updated'], $actions);

        foreach ($kept as $entry) {
            self::assertSame($own, $entry->getLabel());
        }

        foreach ($others as $id) {
            self::assertSame([], $this->entries('id', $id));
        }
    }

    /**
     * @param array<string, string> $columns
     */
    private function entryOfAge(int $days, array $columns = []): string
    {
        $id = Uuid::randomHex();

        self::service(Connection::class)->insert('fib_audit_trail_entry', [
            'id' => Uuid::fromHexToBytes($id),
            'action' => 'login_failed',
            ...$columns,
            'created_at' => (new DateTimeImmutable(sprintf('-%d days', $days), new DateTimeZone('UTC')))
                ->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
    }
}
