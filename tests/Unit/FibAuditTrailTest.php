<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Unit;

use Doctrine\DBAL\Connection;
use Fib\AuditTrail\FibAuditTrail;
use Fib\AuditTrail\Service\DefaultSettings;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\DependencyInjection\Container;

/**
 * Installing must never revert the operator's choices, uninstalling must never drop kept data.
 */
final class FibAuditTrailTest extends TestCase
{
    public function testInstallSeedsOnlyMissingSettings(): void
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('get')->willReturnCallback(
            static fn (string $key): ?array => $key === DefaultSettings::PREFIX . 'recordedEntities' ? [] : null,
        );
        $seeded = [];
        $systemConfig->method('set')->willReturnCallback(
            static function (string $key, mixed $value) use (&$seeded): void {
                $seeded[$key] = $value;
            },
        );

        $this->plugin($systemConfig, $this->createMock(Connection::class))
            ->postInstall($this->createMock(InstallContext::class));

        self::assertCount(count(DefaultSettings::VALUES) - 1, $seeded);
        self::assertArrayNotHasKey(DefaultSettings::PREFIX . 'recordedEntities', $seeded);
        self::assertSame(90, $seeded[DefaultSettings::PREFIX . 'retentionDays']);
        self::assertTrue($seeded[DefaultSettings::PREFIX . 'recordLogins']);
    }

    public function testUninstallDropsTableAndSettings(): void
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->expects(self::exactly(count(DefaultSettings::VALUES)))->method('delete');
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())
            ->method('executeStatement')
            ->with('DROP TABLE IF EXISTS `fib_audit_trail_entry`');

        $this->plugin($systemConfig, $connection)->uninstall($this->uninstallContext(false));
    }

    public function testUninstallKeepsUserData(): void
    {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->expects(self::never())->method('delete');
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeStatement');

        $this->plugin($systemConfig, $connection)->uninstall($this->uninstallContext(true));
    }

    private function plugin(SystemConfigService $systemConfig, Connection $connection): FibAuditTrail
    {
        $container = new Container();
        $container->set(SystemConfigService::class, $systemConfig);
        $container->set(Connection::class, $connection);

        $plugin = new FibAuditTrail(true, '');
        $plugin->setContainer($container);

        return $plugin;
    }

    private function uninstallContext(bool $keepUserData): UninstallContext
    {
        $context = $this->createMock(UninstallContext::class);
        $context->method('keepUserData')->willReturn($keepUserData);

        return $context;
    }
}
