<?php

declare(strict_types=1);

namespace Fib\AuditTrail\ScheduledTask;

use Shopware\Core\Framework\MessageQueue\ScheduledTask\ScheduledTask;

final class CleanupTask extends ScheduledTask
{
    public static function getTaskName(): string
    {
        return 'fib_audit_trail.cleanup';
    }

    public static function getDefaultInterval(): int
    {
        return self::DAILY;
    }

    /**
     * A failed run is retried the next day instead of parking the task for good.
     */
    public static function shouldRescheduleOnFailure(): bool
    {
        return true;
    }
}
