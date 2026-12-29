<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Unit\Service;

use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\DefaultSettings;
use PHPUnit\Framework\TestCase;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * A missing or malformed setting must record nothing instead of failing the write.
 */
final class AuditTrailSettingsTest extends TestCase
{
    public function testListDropsMalformedValues(): void
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('get')->willReturnOnConsecutiveCalls(['product', 5, null, 'order'], null, 'product');
        $settings = new AuditTrailSettings($systemConfig);

        self::assertSame(['product', 'order'], $settings->getRecordedEntities());
        self::assertSame([], $settings->getRecordedRoutes());
        self::assertSame([], $settings->getIntegrationIds());
    }

    public function testEveryCallReadsTheCurrentValue(): void
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('get')->willReturnOnConsecutiveCalls(['product'], ['order']);
        $settings = new AuditTrailSettings($systemConfig);

        self::assertSame(['product'], $settings->getRecordedEntities());
        self::assertSame(['order'], $settings->getRecordedEntities());
    }

    public function testScalarSettingsAreReadUnderThePluginPrefix(): void
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('getBool')->with(DefaultSettings::PREFIX . 'recordLogins')->willReturn(true);
        $systemConfig->method('getInt')->with(DefaultSettings::PREFIX . 'retentionDays')->willReturn(-1);
        $settings = new AuditTrailSettings($systemConfig);

        self::assertTrue($settings->isLoginRecorded());
        self::assertSame(0, $settings->getRetentionDays());
    }
}
