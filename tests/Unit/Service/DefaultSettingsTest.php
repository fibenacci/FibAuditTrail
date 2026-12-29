<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Tests\Unit\Service;

use Fib\AuditTrail\Service\DefaultSettings;
use PHPUnit\Framework\TestCase;

/**
 * Pins the privacy relevant defaults against literals: an entry dropped from a list is personal data in the log.
 */
final class DefaultSettingsTest extends TestCase
{
    public function testPersonalFieldsAreRecordedWithoutValues(): void
    {
        $expected = [
            'email',
            'first_name',
            'last_name',
            'company',
            'street',
            'zipcode',
            'city',
            'phone_number',
            'birthday',
            'remote_address',
            'vat_ids',
            'iban',
            'account_holder',
            'customer_comment',
            'validation_data',
            'maintenance_ip_whitelist',
        ];

        self::assertSame([], array_diff($expected, DefaultSettings::VALUES['namesOnlyFields']));
    }

    public function testPersonalEntitiesAreRecordedWithoutValues(): void
    {
        $expected = [
            'customer',
            'customer_address',
            'order_customer',
            'order_address',
            'newsletter_recipient',
            'flow_sequence',
            'user',
            'user_access_key',
            'integration',
            'system_config',
            'webhook',
        ];

        self::assertSame([], array_diff($expected, DefaultSettings::VALUES['namesOnlyEntities']));
    }
}
