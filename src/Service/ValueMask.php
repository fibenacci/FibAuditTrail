<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service;

use JsonException;

/**
 * Keeps credentials and unwanted values out of an entry. Credentials are recognised here and not
 * by a setting, so nobody can switch the protection off.
 */
final class ValueMask
{
    private const MASK = '***';

    private const CREDENTIAL_WORDS = [
        'password',
        'secret',
        'token',
        'accesskey',
        'apikey',
        'privatekey',
        'credential',
        'hash',
        'deeplinkcode',
    ];

    public static function isCredential(string $name): bool
    {
        $name = self::simplify($name);

        foreach (self::CREDENTIAL_WORDS as $word) {
            if (str_contains($name, $word)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Compared like credential words: the setting is free text and the API shows camelCase names.
     *
     * @param list<string> $names
     */
    public static function isNamed(string $name, array $names): bool
    {
        return in_array(self::simplify($name), array_map(self::simplify(...), $names), true);
    }

    /**
     * Masks credential keys and the given field names at any depth of an array or JSON document.
     * A value with nothing to mask is returned as it came in.
     *
     * @param list<string> $namesOnlyFields
     *
     * @throws JsonException
     */
    public static function inJson(mixed $value, array $namesOnlyFields): mixed
    {
        $document = is_string($value) ? json_decode($value, true) : $value;

        if (!is_array($document)) {
            return $value;
        }

        $masked = self::inArray($document, $namesOnlyFields);

        if ($masked === $document) {
            return $value;
        }

        return json_encode($masked, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<mixed> $document
     * @param list<string> $namesOnlyFields
     *
     * @return array<mixed>
     */
    public static function inArray(array $document, array $namesOnlyFields): array
    {
        return self::maskKeys($document, array_map(self::simplify(...), $namesOnlyFields));
    }

    /**
     * @param array<mixed> $document
     * @param list<string> $hiddenKeys simplified names
     *
     * @return array<mixed>
     */
    private static function maskKeys(array $document, array $hiddenKeys): array
    {
        foreach ($document as $key => $value) {
            $name = (string) $key;

            if (self::isCredential($name) || in_array(self::simplify($name), $hiddenKeys, true)) {
                $document[$key] = self::MASK;
            } elseif (is_array($value)) {
                $document[$key] = self::maskKeys($value, $hiddenKeys);
            }
        }

        return $document;
    }

    /**
     * Columns are snake_case, JSON keys mostly camelCase.
     */
    private static function simplify(string $name): string
    {
        return str_replace('_', '', strtolower(trim($name)));
    }
}
