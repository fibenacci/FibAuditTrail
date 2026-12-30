<?php

declare(strict_types=1);

namespace Fib\AuditTrail\Service;

/**
 * The settings seeded on installation; the only place the default lists live.
 */
final class DefaultSettings
{
    public const PREFIX = 'FibAuditTrail.config.';

    public const VALUES = [
        'recordedEntities' => [
            'product',
            'category',
            'product_manufacturer',
            'property_group',
            'customer',
            'order',
            'cms_page',
            'landing_page',
            'promotion',
            'rule',
            'sales_channel',
            'payment_method',
            'shipping_method',
            'system_config',
            'flow',
            'mail_template',
            'user',
            'acl_role',
            'integration',
        ],
        'namesOnlyEntities' => [
            'customer',
            'customer_address',
            'customer_recovery',
            'order_customer',
            'order_address',
            'product_review',
            'flow_sequence',
            'newsletter_recipient',
            'user',
            'user_recovery',
            'user_access_key',
            'integration',
            'system_config',
            'app',
            'webhook',
        ],
        'namesOnlyFields' => [
            'email',
            'first_name',
            'last_name',
            'customer_name',
            'title',
            'company',
            'department',
            'street',
            'additional_address_line1',
            'additional_address_line2',
            'zipcode',
            'city',
            'phone_number',
            'birthday',
            'remote_address',
            'vat_ids',
            'iban',
            'bic',
            'account_holder',
            'customer_comment',
            'internal_comment',
            'validation_data',
            'maintenance_ip_whitelist',
        ],
        'integrationIds' => [],
        'recordedRoutes' => [
            'api.extension.install',
            'api.extension.uninstall',
            'api.extension.activate',
            'api.extension.deactivate',
            'api.extension.update',
            'api.extension.remove',
            'api.action.cache.delete',
            'api.action.indexing',
        ],
        'recordLogins' => true,
        'retentionDays' => 90,
        'showDashboardCard' => true,
    ];
}
