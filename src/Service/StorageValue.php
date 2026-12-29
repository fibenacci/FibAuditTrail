<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service;

use JsonException;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Reads column values as the database and the DAL write commands hold them: mostly untyped, IDs binary.
 */
final class StorageValue
{
    /**
     * The stored row comes back mostly as strings while the payload is typed.
     *
     * @throws JsonException
     */
    public static function differs(mixed $old, mixed $new): bool
    {
        if ($old === null || $new === null) {
            return $old !== $new;
        }

        if (self::isNumberChange($old, $new)) {
            return (float) $old !== (float) $new;
        }

        return self::comparable($old) !== self::comparable($new);
    }

    /**
     * Column values carry no type, so a UUID is told apart from 16 characters of text by its bytes.
     */
    public static function isBinaryId(string $field, string $value): bool
    {
        if (strlen($value) !== 16) {
            return false;
        }

        if (!mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value) === 1) {
            return true;
        }

        return str_ends_with($field, '_id') && preg_match('/^[\x20-\x7E]+$/', $value) !== 1;
    }

    /**
     * IDs become hex and structures JSON; anything already printable stays as it is.
     *
     * @throws JsonException
     */
    public static function readable(string $field, mixed $value): mixed
    {
        if ($value === null || is_int($value) || is_float($value) || is_bool($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return json_encode($value, \JSON_THROW_ON_ERROR);
        }

        if (self::isBinaryId($field, $value)) {
            return Uuid::fromBytesToHex($value);
        }

        return mb_check_encoding($value, 'UTF-8') ? $value : base64_encode($value);
    }

    /**
     * @phpstan-assert-if-true numeric $old
     * @phpstan-assert-if-true bool|float|int $new
     */
    private static function isNumberChange(mixed $old, mixed $new): bool
    {
        return (is_bool($new) || is_int($new) || is_float($new)) && is_numeric($old);
    }

    /**
     * Key order and spacing of a JSON column can differ between database and serializer.
     *
     * @throws JsonException
     */
    private static function comparable(mixed $value): string
    {
        $decoded = is_string($value) ? json_decode($value, true) : $value;

        if (is_array($decoded)) {
            return json_encode(self::sortKeys($decoded), \JSON_THROW_ON_ERROR);
        }

        return is_scalar($value) ? (string) $value : json_encode($value, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<mixed> $value
     *
     * @return array<mixed>
     */
    private static function sortKeys(array $value): array
    {
        ksort($value);

        return array_map(
            static fn (mixed $item): mixed => is_array($item) ? self::sortKeys($item) : $item,
            $value,
        );
    }
}
