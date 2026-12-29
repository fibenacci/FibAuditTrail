<?php

declare(strict_types=1);

namespace Fib\AuditTrail\ScheduledTask;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\ParameterType;
use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\DefaultSettings;
use Psr\Log\LoggerInterface;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskCollection;
use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTaskHandler;
use Shopware\Core\System\SystemConfig\SystemConfigDefinition;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes entries older than the retention period, except those about this plugin's own settings: shortening
 * the period must not erase the trace of having done so.
 */
#[AsMessageHandler(handles: CleanupTask::class)]
final class CleanupTaskHandler extends ScheduledTaskHandler
{
    private const CHUNK_SIZE = 10000;

    /**
     * @param EntityRepository<ScheduledTaskCollection> $scheduledTaskRepository
     */
    public function __construct(
        EntityRepository $scheduledTaskRepository,
        LoggerInterface $logger,
        private readonly Connection $connection,
        private readonly AuditTrailSettings $settings,
    ) {
        parent::__construct($scheduledTaskRepository, $logger);
    }

    /**
     * @throws Exception
     */
    public function run(): void
    {
        $days = $this->settings->getRetentionDays();

        if ($days === 0) {
            return;
        }

        $cutoff = (new DateTimeImmutable(sprintf('-%d days', $days), new DateTimeZone('UTC')))
            ->format(Defaults::STORAGE_DATE_TIME_FORMAT);

        // Raw SQL: a per-row DAL delete cannot keep up with the inflow. Chunks keep the locks short.
        do {
            $deleted = (int) $this->connection->executeStatement(
                <<<'SQL'
                    DELETE FROM `fib_audit_trail_entry`
                    WHERE `created_at` < :cutoff
                        AND NOT (`entity_name` <=> :settingsEntity AND COALESCE(`label`, '') LIKE :ownSettings)
                    LIMIT :chunkSize
                SQL,
                [
                    'cutoff' => $cutoff,
                    'settingsEntity' => SystemConfigDefinition::ENTITY_NAME,
                    'ownSettings' => DefaultSettings::PREFIX . '%',
                    'chunkSize' => self::CHUNK_SIZE,
                ],
                ['chunkSize' => ParameterType::INTEGER],
            );
        } while ($deleted === self::CHUNK_SIZE);
    }
}
