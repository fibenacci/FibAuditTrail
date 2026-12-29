<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Unit\ScheduledTask;

use Doctrine\DBAL\Connection;
use Fib\AuditTrail\ScheduledTask\CleanupTaskHandler;
use Fib\AuditTrail\Service\AuditTrailSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Pins the chunked deletion, which would take thousands of rows to show against a database.
 */
final class CleanupTaskHandlerTest extends TestCase
{
    public function testDeletesUntilAChunkIsNotFull(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::exactly(3))->method('executeStatement')->willReturn(10000, 10000, 12);

        $this->handler($connection, 90)->run();
    }

    public function testZeroRunsNoStatement(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeStatement');

        $this->handler($connection, 0)->run();
    }

    private function handler(Connection $connection, int $retentionDays): CleanupTaskHandler
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('getInt')->willReturn($retentionDays);

        return new CleanupTaskHandler(
            $this->createMock(EntityRepository::class),
            $this->createMock(LoggerInterface::class),
            $connection,
            new AuditTrailSettings($systemConfig),
        );
    }
}
