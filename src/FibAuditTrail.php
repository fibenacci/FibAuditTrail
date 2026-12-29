<?php

declare(strict_types=1);

namespace Fib\AuditTrail;

use Doctrine\DBAL\Connection;
use Fib\AuditTrail\Service\DefaultSettings;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\InstallContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\System\SystemConfig\SystemConfigService;

final class FibAuditTrail extends Plugin
{
    public function postInstall(InstallContext $installContext): void
    {
        parent::postInstall($installContext);

        $systemConfig = $this->container?->get(SystemConfigService::class);

        if (!$systemConfig instanceof SystemConfigService) {
            return;
        }

        foreach (DefaultSettings::VALUES as $name => $value) {
            $key = DefaultSettings::PREFIX . $name;

            // A reinstall with kept user data must not revert the operator's choices.
            if ($systemConfig->get($key) === null) {
                $systemConfig->set($key, $value);
            }
        }
    }

    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $connection = $this->container?->get(Connection::class);

        if ($connection instanceof Connection) {
            $connection->executeStatement('DROP TABLE IF EXISTS `fib_audit_trail_entry`');
        }

        $systemConfig = $this->container?->get(SystemConfigService::class);

        if (!$systemConfig instanceof SystemConfigService) {
            return;
        }

        // Core only removes keys declared in a config.xml.
        foreach (array_keys(DefaultSettings::VALUES) as $name) {
            $systemConfig->delete(DefaultSettings::PREFIX . $name);
        }
    }
}
