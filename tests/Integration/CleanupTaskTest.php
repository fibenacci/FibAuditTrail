<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Fib\AuditTrail\ScheduledTask\CleanupTask;
use Fib\AuditTrail\ScheduledTask\CleanupTaskHandler;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\Registry\TaskRegistry;
use Shopware\Core\Framework\Uuid\Uuid;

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

    private function entryOfAge(int $days): string
    {
        $id = Uuid::randomHex();

        self::service(Connection::class)->insert('fib_audit_trail_entry', [
            'id' => Uuid::fromHexToBytes($id),
            'action' => 'login_failed',
            'created_at' => (new DateTimeImmutable(sprintf('-%d days', $days), new DateTimeZone('UTC')))
                ->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
    }
}
