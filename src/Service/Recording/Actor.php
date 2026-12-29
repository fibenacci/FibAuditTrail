<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Recording;

/**
 * Who sent the Admin API request. An integration that is not selected only leaves traces of changes to
 * this plugin's own settings.
 */
final class Actor
{
    public function __construct(
        public readonly ?string $userId,
        public readonly ?string $integrationId,
        public readonly bool $selected,
    ) {
    }
}
