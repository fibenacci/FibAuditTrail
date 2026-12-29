<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Recording;

use Doctrine\DBAL\Exception\TableNotFoundException;
use Throwable;

/**
 * State shared by everything one Admin API request writes. Lives on the request, so nothing leaks into
 * the next one.
 */
final class Operation
{
    /**
     * @var array<string, array<string, string|null>> label by root entity name and hex ID
     */
    public array $labels = [];

    /**
     * @var array<string, array<string, mixed>> parent column of a row by entity name and hex ID
     */
    public array $parents = [];

    /**
     * @var array<string, string|null> user name by hex user ID
     */
    public array $userNames = [];

    private bool $missingTableLogged = false;

    public function __construct(public readonly string $id)
    {
    }

    /**
     * A missing table is reported once per request, not once per entry.
     */
    public function isRepeatedFailure(Throwable $throwable): bool
    {
        if (!$throwable instanceof TableNotFoundException) {
            return false;
        }

        $repeated = $this->missingTableLogged;
        $this->missingTableLogged = true;

        return $repeated;
    }
}
