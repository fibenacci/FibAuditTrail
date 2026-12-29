<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

/**
 * The container hands out plain objects; this checks the class and lets the type be known.
 */
trait TypedServices
{
    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected static function service(string $class, ?string $id = null): object
    {
        $service = static::getContainer()->get($id ?? $class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
