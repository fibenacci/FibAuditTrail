<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use Doctrine\DBAL\Connection;
use Fib\AuditTrail\Core\Content\AuditTrailEntry\AuditTrailEntryEntity;
use Fib\AuditTrail\Service\DefaultSettings;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\PlatformRequest;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Shopware\Core\Test\TestDefaults;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

/**
 * Pins settings changes of calls that fail halfway: what was stored has to show, and nothing of the call may
 * surface later under another write.
 */
final class SettingsRecordingTest extends IntegrationTestCase
{
    private const KEY = DefaultSettings::PREFIX . 'recordLogins';

    /**
     * Core writes existing keys one by one and rejects the second one only after the first is stored.
     */
    private const PARTLY_INVALID = [self::KEY => false, ' ' => 1];

    public function testPartlyFailedSaveIsStillRecorded(): void
    {
        $token = $this->login();

        $response = $this->send('POST', '/api/_action/system-config', self::PARTLY_INVALID, $token);

        self::assertSame(400, $response->getStatusCode(), (string) $response->getContent());
        // The row, not the service: core leaves its cache stale when a save fails.
        self::assertSame('{"_value":false}', $this->storedValue());

        $entries = $this->settingEntries();

        self::assertCount(1, $entries);
        self::assertSame(self::KEY, $entries[0]->getLabel());
        self::assertSame($this->userId, $entries[0]->getUserId());
        self::assertSame(
            [['field' => 'configuration_value', 'old' => true, 'new' => false]],
            $entries[0]->getChanges(),
        );
    }

    public function testFailedSaveDoesNotLeakIntoALaterChange(): void
    {
        $token = $this->login();
        $this->send('POST', '/api/_action/system-config', self::PARTLY_INVALID, $token);
        $this->assertSystemWriteRecordsNothing('after a failed request');

        // A call that fails outside any kernel handling, as in a long-running process.
        $this->setting('recordLogins', true);
        $this->failInAdminRequest();
        $this->assertSystemWriteRecordsNothing('after a failed call');

        $this->failInAdminRequest();
        self::service(ResetInterface::class, 'services_resetter')->reset();
        $before = count($this->settingEntries());
        self::service(EventDispatcherInterface::class, 'event_dispatcher')->dispatch(
            new FinishRequestEvent(static::getKernel(), $this->request(), HttpKernelInterface::MAIN_REQUEST),
            KernelEvents::FINISH_REQUEST,
        );

        self::assertCount($before, $this->settingEntries(), 'reset drops what is pending');
    }

    public function testChannelSettingNamesItsSalesChannel(): void
    {
        $this->createUser();
        $this->startAdminRequestOf(new AdminApiSource($this->userId));
        $key = 'Acme.config.channel';
        $channel = TestDefaults::SALES_CHANNEL;

        $this->config()->set($key, 'a', $channel);
        $this->config()->set($key, 'b', $channel);
        $this->config()->set($key, 'b', $channel);
        $this->config()->set($key, null, $channel);

        $changes = [];

        foreach ($this->settingEntries() as $entry) {
            $changes[(string) $entry->getAction()] = $this->changes($entry)['sales_channel_id'] ?? null;
        }

        ksort($changes);

        self::assertCount(3, $this->settingEntries());
        self::assertSame([
            'created' => ['field' => 'sales_channel_id', 'new' => $channel],
            'deleted' => ['field' => 'sales_channel_id', 'old' => $channel],
            'updated' => ['field' => 'sales_channel_id', 'old' => $channel, 'new' => $channel],
        ], $changes);
    }

    public function testTrailSettingChangedByAnUnselectedIntegrationIsRecorded(): void
    {
        $integrationId = Uuid::randomHex();
        $this->startAdminRequestOf(new AdminApiSource(null, $integrationId));

        $this->config()->setMultiple([self::KEY => false, 'core.basicInformation.shopName' => 'Not recorded']);

        $entries = $this->settingEntries();

        self::assertCount(1, $entries);
        self::assertSame(self::KEY, $entries[0]->getLabel());
        self::assertSame($integrationId, $entries[0]->getIntegrationId());
        self::assertSame(
            [['field' => 'configuration_value', 'old' => true, 'new' => false]],
            $entries[0]->getChanges(),
        );
    }

    public function testRenamingATrailSettingKeepsItsKeyAsLabel(): void
    {
        $token = $this->login();
        $this->setting('recordLogins', true);
        $id = self::service(Connection::class)->fetchOne(
            'SELECT LOWER(HEX(`id`)) FROM `system_config` WHERE `configuration_key` = :key',
            ['key' => self::KEY],
        );
        self::assertIsString($id);

        $response = $this->send(
            'PATCH',
            '/api/system-config/' . $id,
            ['configurationKey' => 'Acme.config.moved'],
            $token,
        );

        self::assertSame(204, $response->getStatusCode(), (string) $response->getContent());
        $entries = $this->settingEntries();
        self::assertCount(1, $entries);
        self::assertSame(self::KEY, $entries[0]->getLabel());
        self::assertSame(
            ['field' => 'configuration_key', 'old' => self::KEY, 'new' => 'Acme.config.moved'],
            $this->changes($entries[0])['configuration_key'] ?? null,
        );
    }

    private function startAdminRequestOf(AdminApiSource $source): void
    {
        $this->startAdminRequest('api.action.core.save.system-config');
        $this->request()->attributes->set(
            PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT,
            Context::createDefaultContext($source),
        );
    }

    private function failInAdminRequest(): void
    {
        $this->config()->set(self::KEY, true);
        $this->startAdminRequest('api.action.core.save.system-config');
        $this->request()->attributes->set(
            PlatformRequest::ATTRIBUTE_CONTEXT_OBJECT,
            Context::createDefaultContext(new AdminApiSource($this->userId)),
        );

        try {
            $this->config()->setMultiple(self::PARTLY_INVALID);
            self::fail('The blank key has to be rejected.');
        } catch (Throwable $throwable) {
            self::assertStringContainsString('key', strtolower($throwable->getMessage()));
        }
    }

    private function assertSystemWriteRecordsNothing(string $message): void
    {
        $before = count($this->settingEntries());
        $stack = self::service(RequestStack::class);

        while ($stack->pop() !== null) {
        }

        $this->config()->set('core.basicInformation.shopName', 'written by the system ' . $message);

        self::assertCount($before, $this->settingEntries(), $message);
    }

    private function storedValue(): mixed
    {
        return self::service(Connection::class)->fetchOne(
            <<<'SQL'
                SELECT `configuration_value` FROM `system_config`
                WHERE `configuration_key` = :key AND `sales_channel_id` IS NULL
            SQL,
            ['key' => self::KEY],
        );
    }

    private function request(): Request
    {
        $stack = self::service(RequestStack::class);

        return $stack->getMainRequest() ?? new Request();
    }

    private function config(): SystemConfigService
    {
        return self::service(SystemConfigService::class);
    }

    /**
     * @return list<AuditTrailEntryEntity>
     */
    private function settingEntries(): array
    {
        return $this->entries('entityName', 'system_config');
    }
}
