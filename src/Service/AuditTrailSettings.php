<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service;

use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Typed, uncached view of the settings, so a change applies to the next write.
 */
final class AuditTrailSettings
{
    public function __construct(private readonly SystemConfigService $systemConfig)
    {
    }

    /**
     * @return list<string>
     */
    public function getRecordedEntities(): array
    {
        return $this->getList('recordedEntities');
    }

    /**
     * @return list<string>
     */
    public function getNamesOnlyEntities(): array
    {
        return $this->getList('namesOnlyEntities');
    }

    /**
     * @return list<string>
     */
    public function getNamesOnlyFields(): array
    {
        return $this->getList('namesOnlyFields');
    }

    /**
     * @return list<string>
     */
    public function getIntegrationIds(): array
    {
        return $this->getList('integrationIds');
    }

    /**
     * @return list<string>
     */
    public function getRecordedRoutes(): array
    {
        return $this->getList('recordedRoutes');
    }

    public function isLoginRecorded(): bool
    {
        return $this->systemConfig->getBool(DefaultSettings::PREFIX . 'recordLogins');
    }

    /**
     * 0 keeps entries indefinitely.
     */
    public function getRetentionDays(): int
    {
        return max(0, $this->systemConfig->getInt(DefaultSettings::PREFIX . 'retentionDays'));
    }

    /**
     * An installation from before this setting existed has no value for it.
     */
    public function isDashboardCardShown(): bool
    {
        $value = $this->systemConfig->get(DefaultSettings::PREFIX . 'showDashboardCard');

        return is_bool($value) ? $value : DefaultSettings::VALUES['showDashboardCard'];
    }

    /**
     * @return list<string>
     */
    private function getList(string $name): array
    {
        $value = $this->systemConfig->get(DefaultSettings::PREFIX . $name);

        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }
}
