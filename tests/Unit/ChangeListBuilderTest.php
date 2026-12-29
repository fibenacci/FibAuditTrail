<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Unit;

use Fib\AuditTrail\Service\AuditAction;
use Fib\AuditTrail\Service\AuditTrailSettings;
use Fib\AuditTrail\Service\ChangeListBuilder;
use Fib\AuditTrail\Service\DefaultSettings;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Pins what an entry stores. A regression here writes personal data or credentials into the log.
 */
final class ChangeListBuilderTest extends TestCase
{
    private const ENTITY_ID = '0189a1b2c3d47e8f9a0b1c2d3e4f5061';

    private const OTHER_ID = '0189ffffc3d47e8f9a0b1c2d3e4f5062';

    public function testUpdateListsOldAndNewValues(): void
    {
        $changes = $this->builder()->build(
            'product',
            self::ENTITY_ID,
            AuditAction::Updated,
            [
                'stock' => '5',
                'active' => '1',
                'weight' => '1.500',
                'ean' => null,
                'manufacturer_number' => '007',
                'tax_id' => Uuid::fromHexToBytes(self::ENTITY_ID),
                'price' => '{"gross": 10, "net": 8}',
            ],
            [
                'stock' => 7,
                'active' => true,
                'weight' => 1.5,
                'ean' => '',
                'manufacturer_number' => '7',
                'tax_id' => Uuid::fromHexToBytes(self::OTHER_ID),
                'price' => '{"net":8,"gross":10}',
            ],
        );

        self::assertSame([
            ['field' => 'stock', 'old' => '5', 'new' => 7],
            ['field' => 'ean', 'old' => null, 'new' => ''],
            ['field' => 'manufacturer_number', 'old' => '007', 'new' => '7'],
            ['field' => 'tax_id', 'old' => self::ENTITY_ID, 'new' => self::OTHER_ID],
        ], $changes);
    }

    public function testRemovedRowListsOnlyFilledColumns(): void
    {
        $changes = $this->builder()->build(
            'product',
            self::ENTITY_ID,
            AuditAction::Deleted,
            ['stock' => '0', 'ean' => null, 'manufacturer_number' => ''],
            [],
        );

        self::assertSame(['stock', 'manufacturer_number'], array_column($changes, 'field'));
    }

    public function testSettingIsRecordedWithoutItsStorageWrapper(): void
    {
        $changes = $this->builder(namesOnlyEntities: [])->build(
            'system_config',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['configuration_key' => 'a.limit', 'configuration_value' => '{"_value": 90}'],
            ['configuration_value' => '{"_value":14}'],
        );

        self::assertSame([['field' => 'configuration_value', 'old' => 90, 'new' => 14]], $changes);
    }

    public function testValuesKeptWhateverTheListsSayStillMaskCredentials(): void
    {
        $changes = $this->builder()->buildWithValues(
            'system_config',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['configuration_key' => 'a.apiKey', 'email' => 'a@example.com', 'configuration_value' => 'one'],
            ['email' => 'b@example.com', 'configuration_value' => 'two'],
        );

        self::assertSame([
            ['field' => 'email', 'old' => 'a@example.com', 'new' => 'b@example.com'],
            ['field' => 'configuration_value'],
        ], $changes);
    }

    public function testFieldNamesIncludeFieldsRecordedWithoutValue(): void
    {
        $builder = $this->builder();
        $changes = $builder->build(
            'product',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['stock' => '5', 'email' => 'a@example.com', 'ean' => '1'],
            ['stock' => 6, 'email' => 'b@example.com', 'ean' => '1'],
        );

        self::assertSame(['stock', 'email'], $builder->fieldNames($changes));
        self::assertSame([], $builder->fieldNames([]));
    }

    public function testUpdateWithoutAChangeListsNothing(): void
    {
        $changes = $this->builder()->build(
            'product',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['stock' => '5', 'updated_at' => '2026-01-01 00:00:00.000'],
            ['stock' => 5, 'updated_at' => '2026-02-01 00:00:00.000'],
        );

        self::assertSame([], $changes);
    }

    public function testCreateAndDeleteListValues(): void
    {
        $row = [
            'product_number' => 'SW-1',
            'manufacturer_id' => Uuid::fromHexToBytes(self::OTHER_ID),
            'custom_fields' => ['color' => 'red'],
            'ean' => null,
        ];
        $expected = [
            'product_number' => 'SW-1',
            'manufacturer_id' => self::OTHER_ID,
            'custom_fields' => '{"color":"red"}',
            'ean' => null,
        ];

        $created = $this->builder()->build('product', self::ENTITY_ID, AuditAction::Created, [], $row);
        $deleted = $this->builder()->build('product', self::ENTITY_ID, AuditAction::Deleted, $row, []);

        self::assertSame(array_keys($expected), array_column($created, 'field'));
        self::assertSame(array_values($expected), array_column($created, 'new'));
        // A removed row lists only the columns that held something.
        $filled = array_filter($expected, static fn (mixed $value): bool => $value !== null);
        self::assertSame(array_keys($filled), array_column($deleted, 'field'));
        self::assertSame(array_values($filled), array_column($deleted, 'old'));
        self::assertArrayNotHasKey('old', $created[0]);
        self::assertArrayNotHasKey('new', $deleted[0]);
    }

    public function testActionWithoutFieldChangesIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->builder()->build('product', self::ENTITY_ID, AuditAction::Login, [], []);
    }

    public function testNamesOnlyEntityAndFieldCarryNoValue(): void
    {
        $customer = $this->builder()->build(
            'customer',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['customer_number' => '1', 'active' => '1'],
            ['customer_number' => '2', 'active' => 1],
        );
        $pluginEntity = $this->builder()->build(
            'acme_contact',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            ['email' => 'jane@example.com', 'label' => 'Office'],
        );

        self::assertSame([['field' => 'customer_number']], $customer);
        self::assertSame([['field' => 'email'], ['field' => 'label', 'new' => 'Office']], $pluginEntity);

        $dependant = $this->builder()->build(
            'order_tag',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            ['label' => 'Office'],
            rootEntityName: 'order_customer',
        );

        self::assertSame([['field' => 'label']], $dependant);
    }

    public function testNamesOnlyFieldsMatchWhateverTheSpelling(): void
    {
        $changes = $this->builder([], ['productNumber', 'Ean', ' first_name ', 'additionalAddressLine1'])->build(
            'product',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['product_number' => '1', 'ean' => '1', 'first_name' => 'a', 'additional_address_line1' => 'a'],
            ['product_number' => '2', 'ean' => '2', 'first_name' => 'b', 'additional_address_line1' => 'b'],
        );

        self::assertSame([
            ['field' => 'product_number'],
            ['field' => 'ean'],
            ['field' => 'first_name'],
            ['field' => 'additional_address_line1'],
        ], $changes);
    }

    public function testCredentialFieldsAreMaskedWhateverTheSettings(): void
    {
        $fields = [
            'password',
            'legacy_password',
            'client_secret',
            'clientSecret',
            'api_token',
            'accessKey',
            'access_key',
            'apiKey',
            'private_key',
            'credentials',
            'order_hash',
            'pin',
        ];

        $changes = $this->builder([], [])->build(
            'user',
            self::ENTITY_ID,
            AuditAction::Updated,
            array_fill_keys($fields, 'old-value'),
            array_fill_keys($fields, 'new-value'),
            ['pin'],
        );

        self::assertSame(array_map(static fn (string $field): array => ['field' => $field], $fields), $changes);
    }

    public function testCredentialKeysInsideJsonAreMasked(): void
    {
        $changes = $this->builder()->build(
            'product',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['custom_fields' => '{"color":"red","apiKey":"old-key"}', 'config' => '{"a": 1}'],
            [
                'custom_fields' => '{"color":"blue","apiKey":"new-key"}',
                'config' => ['nested' => [['client_secret' => 's', 'firstName' => 'Jane', 'size' => 2]]],
            ],
        );

        self::assertSame([
            [
                'field' => 'custom_fields',
                'old' => '{"color":"red","apiKey":"***"}',
                'new' => '{"color":"blue","apiKey":"***"}',
            ],
            [
                'field' => 'config',
                'old' => '{"a": 1}',
                'new' => '{"nested":[{"client_secret":"***","firstName":"***","size":2}]}',
            ],
        ], $changes);
    }

    public function testSystemConfigValueWithCredentialKeyIsMasked(): void
    {
        $builder = $this->builder([]);

        $updated = $builder->build(
            'system_config',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['configuration_key' => 'Acme.config.apiKey', 'configuration_value' => '{"_value":"old"}'],
            ['configuration_value' => '{"_value":"new"}'],
        );
        $created = $builder->build(
            'system_config',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            ['configuration_key' => 'Acme.config.clientSecret', 'configuration_value' => '{"_value":"new"}'],
        );
        $harmless = $builder->build(
            'system_config',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['configuration_key' => 'core.basicInformation.shopName', 'configuration_value' => '{"_value":"A"}'],
            ['configuration_value' => '{"_value":"B"}'],
        );

        self::assertSame([['field' => 'configuration_value']], $updated);
        self::assertSame(['field' => 'configuration_value'], $created[1]);
        self::assertSame('B', $harmless[0]['new'] ?? null);
    }

    public function testRenamedSettingIsMaskedWhenEitherKeyIsACredential(): void
    {
        $builder = $this->builder([]);

        foreach ([['Acme.apiKey', 'Acme.name'], ['Acme.name', 'Acme.apiKey']] as [$oldKey, $newKey]) {
            $changes = $builder->build(
                'system_config',
                self::ENTITY_ID,
                AuditAction::Updated,
                ['configuration_key' => $oldKey, 'configuration_value' => '{"_value":"old"}'],
                ['configuration_key' => $newKey, 'configuration_value' => '{"_value":"new"}'],
            );

            self::assertSame(['field' => 'configuration_value'], $changes[1] ?? null, $oldKey);
        }
    }

    public function testDeepLinkCodeIsACredential(): void
    {
        $changes = $this->builder([])->build(
            'order',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            ['deep_link_code' => 'abc', 'custom_fields' => '{"deepLinkCode":"abc"}'],
        );

        self::assertSame([
            ['field' => 'deep_link_code'],
            ['field' => 'custom_fields', 'new' => '{"deepLinkCode":"***"}'],
        ], $changes);
    }

    public function testProductReviewIsRecordedWithoutValuesByDefault(): void
    {
        $changes = $this->builder()->build(
            'product_review',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            ['content' => 'Signed, Jane Doe'],
            rootEntityName: 'product',
        );

        self::assertSame([['field' => 'content']], $changes);
    }

    public function testFlowActionsPaymentValidationDataAndIpListCarryNoValueByDefault(): void
    {
        $flow = $this->builder()->build(
            'flow_sequence',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            ['config' => '{"recipient":{"data":{"jane@example.com":"Jane"}}}'],
            rootEntityName: 'flow',
        );
        $transaction = $this->builder()->build(
            'order_transaction',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            ['validation_data' => '{"token":"abc"}'],
            rootEntityName: 'order',
        );
        $salesChannel = $this->builder()->build(
            'sales_channel',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            ['maintenance_ip_whitelist' => '["203.0.113.7"]'],
        );

        self::assertSame([['field' => 'config']], $flow);
        self::assertSame([['field' => 'validation_data']], $transaction);
        self::assertSame([['field' => 'maintenance_ip_whitelist']], $salesChannel);
    }

    public function testRedeemedCodeKeepsTheCustomerNameOutByDefault(): void
    {
        $changes = $this->builder()->build(
            'promotion_individual_code',
            self::ENTITY_ID,
            AuditAction::Deleted,
            ['payload' => '{"customerName":"Jane Doe"}'],
            [],
            rootEntityName: 'promotion',
        );

        self::assertSame([['field' => 'payload', 'old' => '{"customerName":"***"}']], $changes);
    }

    public function testLongValueIsTruncated(): void
    {
        $changes = $this->builder()->build(
            'product',
            self::ENTITY_ID,
            AuditAction::Updated,
            ['description' => 'short', 'keywords' => str_repeat('a', 255)],
            ['description' => str_repeat('ä', 300), 'keywords' => str_repeat('b', 255)],
        );

        self::assertSame(
            ['field' => 'description', 'old' => 'short', 'new' => str_repeat('ä', 255), 'truncated' => true],
            $changes[0],
        );
        self::assertArrayNotHasKey('truncated', $changes[1]);
    }

    public function testTechnicalFieldsAreSkipped(): void
    {
        $changes = $this->builder()->build(
            'product_translation',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            [
                'id' => Uuid::fromHexToBytes(self::ENTITY_ID),
                'version_id' => Uuid::fromHexToBytes(self::OTHER_ID),
                'product_version_id' => Uuid::fromHexToBytes(self::OTHER_ID),
                'product_id' => Uuid::fromHexToBytes(self::ENTITY_ID),
                'created_at' => '2026-01-01 00:00:00.000',
                'updated_at' => '2026-01-01 00:00:00.000',
                'created_by_id' => Uuid::fromHexToBytes(self::OTHER_ID),
                'updated_by_id' => Uuid::fromHexToBytes(self::OTHER_ID),
                'language_id' => Uuid::fromHexToBytes(self::OTHER_ID),
            ],
        );

        self::assertSame([['field' => 'language_id', 'new' => self::OTHER_ID]], $changes);
    }

    public function testSixteenCharactersOfTextAreNotReadAsAnId(): void
    {
        $changes = $this->builder()->build(
            'order_transaction_capture',
            self::ENTITY_ID,
            AuditAction::Created,
            [],
            ['external_id' => 'PAYID-1234567890', 'name' => 'Grüße aus Köln'],
        );

        self::assertSame(['PAYID-1234567890', 'Grüße aus Köln'], array_column($changes, 'new'));
    }

    /**
     * @param list<string> $namesOnlyEntities
     * @param list<string> $namesOnlyFields
     */
    private function builder(
        array $namesOnlyEntities = DefaultSettings::VALUES['namesOnlyEntities'],
        array $namesOnlyFields = DefaultSettings::VALUES['namesOnlyFields'],
    ): ChangeListBuilder {
        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('get')->willReturnMap([
            [DefaultSettings::PREFIX . 'namesOnlyEntities', null, $namesOnlyEntities],
            [DefaultSettings::PREFIX . 'namesOnlyFields', null, $namesOnlyFields],
        ]);

        return new ChangeListBuilder(new AuditTrailSettings($systemConfig));
    }
}
