<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service;

use InvalidArgumentException;
use JsonException;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Turns the storage values of one written entity into the `changes` list of its entry.
 *
 * @phpstan-type Change array{field: string, old?: mixed, new?: mixed, truncated?: true}
 */
final class ChangeListBuilder
{
    private const MAX_LENGTH = 255;

    private const SKIPPED_FIELDS = ['id', 'version_id', 'created_at', 'updated_at', 'created_by_id', 'updated_by_id'];

    public function __construct(private readonly AuditTrailSettings $settings)
    {
    }

    /**
     * @param string $entityId hex ID the entry is filed under
     * @param array<string, mixed> $before stored row by column name, empty for a create
     * @param array<string, mixed> $payload written values by column name, empty for a delete
     * @param list<string> $passwordFields column names backed by a DAL password field
     * @param string|null $rootEntityName its names-only setting passes on to this entity
     *
     * @return list<Change>
     *
     * @throws InvalidArgumentException for an action that has no field changes
     * @throws JsonException
     */
    public function build(
        string $entityName,
        string $entityId,
        AuditAction $action,
        array $before,
        array $payload,
        array $passwordFields = [],
        ?string $rootEntityName = null,
    ): array {
        $owners = [$entityName, $rootEntityName];
        $namesOnly = array_intersect($this->settings->getNamesOnlyEntities(), $owners) !== [];
        $changes = $this->fieldChanges(
            $entityName,
            $entityId,
            $action,
            $before,
            $payload,
            $passwordFields,
            $this->settings->getNamesOnlyFields(),
        );

        if ($namesOnly) {
            $changes = array_map(static fn (array $change): array => ['field' => $change['field']], $changes);
        }

        return $this->withSalesChannel($entityName, $action, $before, $payload, $changes);
    }

    /**
     * Records every value whatever the list of entities recorded without values says; only the given
     * fields and credentials stay masked.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $payload
     * @param list<string> $passwordFields
     * @param list<string> $namesOnlyFields
     *
     * @return list<Change>
     *
     * @throws InvalidArgumentException
     * @throws JsonException
     */
    public function buildWithValues(
        string $entityName,
        string $entityId,
        AuditAction $action,
        array $before,
        array $payload,
        array $passwordFields = [],
        array $namesOnlyFields = [],
    ): array {
        $changes = $this->fieldChanges(
            $entityName,
            $entityId,
            $action,
            $before,
            $payload,
            $passwordFields,
            $namesOnlyFields,
        );

        return $this->withSalesChannel($entityName, $action, $before, $payload, $changes);
    }

    /**
     * @param list<Change> $changes
     *
     * @return list<string> in the order of the list
     */
    public function fieldNames(array $changes): array
    {
        return array_column($changes, 'field');
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $payload
     * @param list<string> $passwordFields
     * @param list<string> $namesOnlyFields
     *
     * @return list<Change>
     *
     * @throws InvalidArgumentException
     * @throws JsonException
     */
    private function fieldChanges(
        string $entityName,
        string $entityId,
        AuditAction $action,
        array $before,
        array $payload,
        array $passwordFields,
        array $namesOnlyFields,
    ): array {
        if ($entityName === 'system_config') {
            $before = $this->unwrapSetting($before);
            $payload = $this->unwrapSetting($payload);
        }

        $passwordFields = [...$passwordFields, ...$this->credentialColumns($entityName, $before, $payload)];
        $changes = [];

        foreach ($this->listedValues($action, $before, $payload) as $field => $value) {
            if (!$this->isListed($field, $value, $entityId, $action, $before)) {
                continue;
            }

            $changes[] = $this->isMasked($field, $namesOnlyFields, $passwordFields)
                ? ['field' => $field]
                : $this->change($field, $action, $before, $value, $namesOnlyFields);
        }

        return $changes;
    }

    /**
     * A channel's setting reads like the global one without its sales channel, so that ID is always
     * listed with its value. It does not make an unchanged setting an update.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $payload
     * @param list<Change> $changes
     *
     * @return list<Change>
     *
     * @throws JsonException
     */
    private function withSalesChannel(
        string $entityName,
        AuditAction $action,
        array $before,
        array $payload,
        array $changes,
    ): array {
        $field = 'sales_channel_id';
        $old = $before[$field] ?? null;
        $new = array_key_exists($field, $payload) ? $payload[$field] : $old;

        if ($entityName !== 'system_config' || ($old === null && $new === null)) {
            return $changes;
        }

        if ($action === AuditAction::Updated && $changes === []) {
            return [];
        }

        $change = ['field' => $field];

        if ($action !== AuditAction::Created) {
            $change['old'] = StorageValue::readable($field, $old);
        }

        if ($action !== AuditAction::Deleted) {
            $change['new'] = StorageValue::readable($field, $new);
        }

        $others = array_filter($changes, static fn (array $other): bool => $other['field'] !== $field);

        return [...array_values($others), $change];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private function listedValues(AuditAction $action, array $before, array $payload): array
    {
        return match ($action) {
            AuditAction::Created, AuditAction::Updated => $payload,
            // Empty columns of a removed row say nothing.
            AuditAction::Deleted => array_filter($before, static fn (mixed $value): bool => $value !== null),
            default => throw new InvalidArgumentException(sprintf('Action "%s" has no field changes.', $action->value)),
        };
    }

    /**
     * @param array<string, mixed> $before
     * @param list<string> $namesOnlyFields
     *
     * @return Change
     *
     * @throws JsonException
     */
    private function change(
        string $field,
        AuditAction $action,
        array $before,
        mixed $value,
        array $namesOnlyFields,
    ): array {
        $change = ['field' => $field];
        $truncated = false;

        if ($action !== AuditAction::Created) {
            $old = $action === AuditAction::Deleted ? $value : ($before[$field] ?? null);
            $change['old'] = $this->normalize($field, ValueMask::inJson($old, $namesOnlyFields), $truncated);
        }

        if ($action !== AuditAction::Deleted) {
            $change['new'] = $this->normalize($field, ValueMask::inJson($value, $namesOnlyFields), $truncated);
        }

        if ($truncated) {
            $change['truncated'] = true;
        }

        return $change;
    }

    /**
     * @param array<string, mixed> $before
     *
     * @throws JsonException
     */
    private function isListed(string $field, mixed $value, string $entityId, AuditAction $action, array $before): bool
    {
        if ($this->isSkipped($field, $value, $entityId)) {
            return false;
        }

        return $action !== AuditAction::Updated || StorageValue::differs($before[$field] ?? null, $value);
    }

    private function isSkipped(string $field, mixed $value, string $entityId): bool
    {
        if (in_array($field, self::SKIPPED_FIELDS, true) || str_ends_with($field, '_version_id')) {
            return true;
        }

        return str_ends_with($field, '_id')
            && is_string($value)
            && StorageValue::isBinaryId($field, $value)
            && Uuid::fromBytesToHex($value) === $entityId;
    }

    /**
     * A setting is stored as `{"_value": …}`; only what is inside was ever chosen by someone.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function unwrapSetting(array $row): array
    {
        $stored = $row['configuration_value'] ?? null;
        $document = is_string($stored) ? json_decode($stored, true) : $stored;

        if (is_array($document) && array_key_exists('_value', $document)) {
            $row['configuration_value'] = $document['_value'];
        }

        return $row;
    }

    /**
     * The value column of a setting says nothing; its key tells whether it holds a credential.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function credentialColumns(string $entityName, array $before, array $payload): array
    {
        if ($entityName !== 'system_config') {
            return [];
        }

        // Both, so that renaming a key uncovers neither the old nor the new value.
        foreach ([$before['configuration_key'] ?? null, $payload['configuration_key'] ?? null] as $key) {
            if (is_string($key) && ValueMask::isCredential($key)) {
                return ['configuration_value'];
            }
        }

        return [];
    }

    /**
     * @param list<string> $namesOnlyFields
     * @param list<string> $passwordFields
     */
    private function isMasked(string $field, array $namesOnlyFields, array $passwordFields): bool
    {
        return ValueMask::isNamed($field, $namesOnlyFields)
            || in_array($field, $passwordFields, true)
            || ValueMask::isCredential($field);
    }

    /**
     * @throws JsonException
     */
    private function normalize(string $field, mixed $value, bool &$truncated): mixed
    {
        $value = StorageValue::readable($field, $value);

        if (is_string($value) && mb_strlen($value) > self::MAX_LENGTH) {
            $truncated = true;

            return mb_substr($value, 0, self::MAX_LENGTH);
        }

        return $value;
    }
}
