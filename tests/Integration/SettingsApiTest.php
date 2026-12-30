<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Integration;

use Fib\AuditTrail\Service\DefaultSettings;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pins the settings routes. A regression here saves a list that records nothing, or lets a viewer switch
 * the trail off.
 */
final class SettingsApiTest extends IntegrationTestCase
{
    private const SETTINGS = '/api/_action/fib-audit-trail/settings';

    private const OPTIONS = '/api/_action/fib-audit-trail/options';

    private const EDITOR = ['fib_audit_trail.viewer', 'fib_audit_trail.editor'];

    public function testViewerReadsButCannotWrite(): void
    {
        $token = $this->login(['fib_audit_trail.viewer']);

        self::assertSame(DefaultSettings::VALUES, $this->json($this->send('GET', self::SETTINGS, [], $token)));
        self::assertSame(403, $this->send('POST', self::SETTINGS, ['retentionDays' => 0], $token)->getStatusCode());
        self::assertSame(403, $this->send('GET', self::OPTIONS, [], $token)->getStatusCode());

        $token = $this->login([]);

        self::assertSame(403, $this->send('GET', self::SETTINGS, [], $token)->getStatusCode());
    }

    public function testInvalidValuesAreRejectedAndNothingIsSaved(): void
    {
        $token = $this->login(self::EDITOR);
        $invalid = [
            'recordedEntities' => [['prodcut'], ['product_translation'], ['fib_audit_trail_entry'], 'product', [1]],
            'namesOnlyEntities' => [['nothing']],
            'namesOnlyFields' => [[''], ['a' => 'email']],
            'integrationIds' => [['not-an-id']],
            'recordedRoutes' => [['api.action.does-not-exist'], ['api.oauth.token'], ['frontend.home.page']],
            'recordLogins' => ['false', 0],
            'retentionDays' => [-1, '30', 1.5],
            'unknownSetting' => [true],
        ];

        foreach ($invalid as $name => $values) {
            foreach ($values as $value) {
                $response = $this->send('POST', self::SETTINGS, ['retentionDays' => 7, $name => $value], $token);
                $message = $name . ': ' . $response->getContent();

                self::assertSame(400, $response->getStatusCode(), $message);
                self::assertStringContainsString('"pointer":"\/' . $name . '"', (string) $response->getContent());
            }
        }

        // A list instead of an object names no setting.
        self::assertSame(400, $this->send('POST', self::SETTINGS, ['recordLogins'], $token)->getStatusCode());
        self::assertSame(DefaultSettings::VALUES, $this->json($this->send('GET', self::SETTINGS, [], $token)));
    }

    public function testSavedSettingsApplyAndAreRecorded(): void
    {
        $token = $this->login(self::EDITOR);
        $values = [
            'recordedEntities' => ['tag'],
            'namesOnlyEntities' => [],
            'namesOnlyFields' => ['email'],
            'integrationIds' => [Uuid::randomHex()],
            'recordedRoutes' => ['api.action.cache.delete'],
            'recordLogins' => false,
            'retentionDays' => 0,
            'showDashboardCard' => false,
        ];

        self::assertSame($values, $this->json($this->send('POST', self::SETTINGS, $values, $token)));
        self::assertSame($values, $this->json($this->send('GET', self::SETTINGS, [], $token)));

        $recorded = [];

        foreach ($this->entries('rootEntityName', 'system_config') as $entry) {
            $recorded[(string) $entry->getLabel()] = $this->changes($entry)['configuration_value'];
        }

        self::assertSame(90, $recorded[DefaultSettings::PREFIX . 'retentionDays']['old']);
        self::assertSame(0, $recorded[DefaultSettings::PREFIX . 'retentionDays']['new']);

        $admin = $this->login();
        $this->send('POST', '/api/tag', ['name' => 'audit'], $admin);

        self::assertCount(1, $this->entries('entityName', 'tag'));
        // Login recording was switched off before the administrator signed in.
        self::assertSame(['created'], array_map(
            static fn ($entry): string => $entry->getAction(),
            $this->entries('userId', $this->userId),
        ));
    }

    public function testDashboardCardShowsUnlessSwitchedOff(): void
    {
        $token = $this->login(self::EDITOR);
        $shown = fn (): mixed => $this->json($this->send('GET', self::SETTINGS, [], $token))['showDashboardCard'];

        // As on an installation from before the setting existed.
        self::service(SystemConfigService::class)->delete(DefaultSettings::PREFIX . 'showDashboardCard');
        self::assertTrue($shown());

        $this->send('POST', self::SETTINGS, ['showDashboardCard' => false], $token);
        self::assertFalse($shown());

        self::assertSame(400, $this->send('POST', self::SETTINGS, ['showDashboardCard' => 'no'], $token)->getStatusCode());
        self::assertFalse($shown());
    }

    public function testAStaleSavedValueCanBeSavedAgain(): void
    {
        $this->setting('recordedEntities', ['gone_plugin_entity']);
        $token = $this->login(self::EDITOR);
        $values = ['recordedEntities' => ['gone_plugin_entity', 'product']];

        self::assertSame(200, $this->send('POST', self::SETTINGS, $values, $token)->getStatusCode());
    }

    public function testOptionsOfferEveryDefaultAndNothingUnselectable(): void
    {
        /** @var array{entities: list<string>, routes: list<string>} $options */
        $options = $this->json($this->send('GET', self::OPTIONS, [], $this->login(self::EDITOR)));

        foreach (['recordedEntities', 'namesOnlyEntities'] as $name) {
            self::assertSame([], array_diff(DefaultSettings::VALUES[$name], $options['entities']), $name);
        }

        self::assertSame([], array_diff(DefaultSettings::VALUES['recordedRoutes'], $options['routes']));
        self::assertSame([], array_intersect(
            ['product_translation', 'product_category', 'user_config', 'notification', 'fib_audit_trail_entry'],
            $options['entities'],
        ));
        self::assertSame([], array_values(array_filter(
            $options['entities'],
            static fn (string $name): bool => str_ends_with($name, '_translation'),
        )));
        self::assertNotContains('api.oauth.token', $options['routes']);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        /** @var array<string, mixed> $body */
        $body = json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR);

        return $body;
    }
}
