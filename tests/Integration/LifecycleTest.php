<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use Doctrine\DBAL\Connection;
use Fib\AuditTrail\FibAuditTrail;
use Fib\AuditTrail\Migration\Migration1798534800CreateAuditTrailEntry;
use Fib\AuditTrail\Migration\Migration1798549200IndexAuditTrailEntry;
use Fib\AuditTrail\Service\DefaultSettings;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Migration\MigrationCollection;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Pins install and uninstall on the real database. Not inside a transaction: dropping a table commits, so
 * each test puts the table and the settings back itself.
 */
final class LifecycleTest extends TestCase
{
    use KernelTestBehaviour;
    use TypedServices;

    /**
     * @var array<string, array<mixed>|bool|float|int|string|null> by setting name
     */
    private array $settings = [];

    public static function setUpBeforeClass(): void
    {
        IntegrationTestCase::setUpBeforeClass();
    }

    protected function setUp(): void
    {
        $stack = self::service(RequestStack::class);

        while ($stack->pop() !== null) {
        }

        $this->settings = $this->storedSettings();
    }

    protected function tearDown(): void
    {
        $this->migrate();

        foreach ($this->settings as $name => $value) {
            $this->config()->set(DefaultSettings::PREFIX . $name, $value);
        }
    }

    public function testDefaultsAfterInstall(): void
    {
        $this->removeSettings();

        $this->plugin()->postInstall($this->installContext());

        self::assertEquals(DefaultSettings::VALUES, $this->storedSettings());

        $this->config()->set(DefaultSettings::PREFIX . 'retentionDays', 5);
        $this->config()->set(DefaultSettings::PREFIX . 'recordLogins', false);
        $this->plugin()->postInstall($this->installContext());

        self::assertSame(5, $this->storedSettings()['retentionDays']);
        self::assertFalse($this->storedSettings()['recordLogins']);
    }

    public function testUninstallDropsTheTable(): void
    {
        $this->removeSettings();
        $this->plugin()->postInstall($this->installContext());
        $this->config()->set(DefaultSettings::PREFIX . 'retentionDays', 5);
        $kept = $this->storedSettings();

        $this->plugin()->uninstall($this->uninstallContext(true));

        self::assertTrue($this->tableExists());
        self::assertSame($kept, $this->storedSettings());

        $this->plugin()->uninstall($this->uninstallContext(false));

        self::assertFalse($this->tableExists());
        self::assertEquals(0, self::service(Connection::class)->fetchOne(
            <<<'SQL'
                SELECT COUNT(*) FROM `system_config` WHERE `configuration_key` LIKE 'FibAuditTrail.config.%'
            SQL,
        ));
    }

    public function testIndexMigrationCanRunAgain(): void
    {
        self::service(Connection::class)->executeStatement('DROP TABLE `fib_audit_trail_entry`');
        $this->migrate();

        (new Migration1798549200IndexAuditTrailEntry())->update(self::service(Connection::class));

        self::assertEquals([
            'PRIMARY' => 'id',
            'idx.fib_audit_trail_entry.created_at' => 'created_at',
            'idx.fib_audit_trail_entry.entity_id' => 'entity_id',
            'idx.fib_audit_trail_entry.entity_name' => 'entity_name',
            'idx.fib_audit_trail_entry.label' => 'label',
            'idx.fib_audit_trail_entry.operation_root' => 'operation_id,root_entity_name,root_entity_id,created_at,entity_name',
            'idx.fib_audit_trail_entry.root' => 'root_entity_name,root_entity_id,created_at',
            'idx.fib_audit_trail_entry.user' => 'user_id,created_at',
        ], self::service(Connection::class)->fetchAllKeyValue(
            <<<'SQL'
                SELECT `INDEX_NAME`, GROUP_CONCAT(`COLUMN_NAME` ORDER BY `SEQ_IN_INDEX`)
                FROM `information_schema`.`STATISTICS`
                WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_NAME` = 'fib_audit_trail_entry'
                GROUP BY `INDEX_NAME`
            SQL,
        ));
    }

    private function migrate(): void
    {
        (new Migration1798534800CreateAuditTrailEntry())->update(self::service(Connection::class));
        (new Migration1798549200IndexAuditTrailEntry())->update(self::service(Connection::class));
    }

    private function tableExists(): bool
    {
        return self::service(Connection::class)
            ->createSchemaManager()
            ->tablesExist(['fib_audit_trail_entry']);
    }

    /**
     * @return array<string, array<mixed>|bool|float|int|string|null>
     */
    private function storedSettings(): array
    {
        $values = [];

        foreach (array_keys(DefaultSettings::VALUES) as $name) {
            $values[$name] = $this->config()->get(DefaultSettings::PREFIX . $name);
        }

        return $values;
    }

    private function removeSettings(): void
    {
        foreach (array_keys(DefaultSettings::VALUES) as $name) {
            $this->config()->delete(DefaultSettings::PREFIX . $name);
        }
    }

    private function plugin(): FibAuditTrail
    {
        $plugin = static::getKernel()->getBundle('FibAuditTrail');
        self::assertInstanceOf(FibAuditTrail::class, $plugin);

        return $plugin;
    }

    private function installContext(): InstallContext
    {
        return new InstallContext(
            $this->plugin(),
            Context::createDefaultContext(),
            '6.6.0.0',
            '0.1.0',
            $this->createMock(MigrationCollection::class),
        );
    }

    private function uninstallContext(bool $keepUserData): UninstallContext
    {
        return new UninstallContext(
            $this->plugin(),
            Context::createDefaultContext(),
            '6.6.0.0',
            '0.1.0',
            $this->createMock(MigrationCollection::class),
            $keepUserData,
        );
    }

    private function config(): SystemConfigService
    {
        return self::service(SystemConfigService::class);
    }
}
