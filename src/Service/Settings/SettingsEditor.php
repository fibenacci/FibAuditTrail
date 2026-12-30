<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service\Settings;

use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\DefaultSettings;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\Framework\Validation\Exception\ConstraintViolationException;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Reads and saves the settings of the plugin, for users who have no `system_config` privileges.
 *
 * @phpstan-type Settings array{recordedEntities: list<string>, namesOnlyEntities: list<string>,
 *     namesOnlyFields: list<string>, integrationIds: list<string>, recordedRoutes: list<string>,
 *     recordLogins: bool, retentionDays: int, showDashboardCard: bool}
 */
final class SettingsEditor
{
    public function __construct(
        private readonly AuditTrailSettings $settings,
        private readonly SettingsOptions $options,
        private readonly SystemConfigService $systemConfig,
    ) {
    }

    /**
     * @return Settings
     */
    public function read(): array
    {
        return [
            'recordedEntities' => $this->settings->getRecordedEntities(),
            'namesOnlyEntities' => $this->settings->getNamesOnlyEntities(),
            'namesOnlyFields' => $this->settings->getNamesOnlyFields(),
            'integrationIds' => $this->settings->getIntegrationIds(),
            'recordedRoutes' => $this->settings->getRecordedRoutes(),
            'recordLogins' => $this->settings->isLoginRecorded(),
            'retentionDays' => $this->settings->getRetentionDays(),
            'showDashboardCard' => $this->settings->isDashboardCardShown(),
        ];
    }

    /**
     * Saves the given settings and leaves the others; nothing is saved when one of them is invalid.
     *
     * @param array<mixed> $values by setting name
     *
     * @throws ConstraintViolationException
     */
    public function save(array $values): void
    {
        $violations = $this->violations($values);

        if ($violations->count() > 0) {
            throw new ConstraintViolationException($violations, $values);
        }

        $config = [];

        foreach ($values as $name => $value) {
            // The types a valid setting can have.
            if (is_bool($value) || is_int($value) || is_array($value)) {
                $config[DefaultSettings::PREFIX . $name] = $value;
            }
        }

        if ($config !== []) {
            $this->systemConfig->setMultiple($config);
        }
    }

    /**
     * @param array<mixed> $values by setting name
     */
    private function violations(array $values): ConstraintViolationList
    {
        $violations = new ConstraintViolationList();
        $current = $this->read();

        foreach ($values as $name => $value) {
            $error = array_key_exists($name, $current)
                ? $this->error($name, $value, $current)
                : 'This setting does not exist.';

            if ($error !== null) {
                $violations->add(new ConstraintViolation($error, $error, [], null, '/' . $name, $value));
            }
        }

        return $violations;
    }

    /**
     * @param Settings $current
     */
    private function error(string $name, mixed $value, array $current): ?string
    {
        return match ($name) {
            'recordLogins', 'showDashboardCard' => is_bool($value) ? null : 'A boolean is expected.',
            'retentionDays' => is_int($value) && $value >= 0 ? null : 'A whole number of at least 0 is expected.',
            default => $this->listError($name, $value, $current),
        };
    }

    /**
     * @param Settings $current
     */
    private function listError(string $name, mixed $value, array $current): ?string
    {
        if (!is_array($value) || !array_is_list($value)) {
            return 'A list of strings is expected.';
        }

        $texts = array_values(array_filter($value, static fn (mixed $text): bool => is_string($text) && $text !== ''));

        if ($texts !== $value) {
            return 'A list of strings is expected.';
        }

        $unknown = $this->unknown($name, $texts, $current);

        return $unknown === [] ? null : sprintf('Unknown values: %s', implode(', ', $unknown));
    }

    /**
     * A saved value stays valid after its entity or route is gone, or the list could not be saved again.
     *
     * @param list<string> $values
     * @param Settings $current
     *
     * @return array<string>
     */
    private function unknown(string $name, array $values, array $current): array
    {
        return match ($name) {
            'recordedEntities', 'namesOnlyEntities' => array_diff($values, $this->options->entities(), $current[$name]),
            'recordedRoutes' => array_diff($values, $this->options->routes(), $current[$name]),
            'integrationIds' => array_filter($values, static fn (string $id): bool => !Uuid::isValid($id)),
            default => [],
        };
    }
}
