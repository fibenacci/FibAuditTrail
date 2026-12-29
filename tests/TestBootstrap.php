<?php

declare(strict_types=1);

use Composer\Autoload\ClassLoader;

// The unit suite needs no kernel or database, so the plugin does not have to be installed.
// Uses the autoloader of the surrounding Shopware project, or the plugin's own in a bare checkout.
$projectAutoload = __DIR__ . '/../../../../vendor/autoload.php';
/** @var ClassLoader $loader */
$loader = require is_file($projectAutoload) ? $projectAutoload : __DIR__ . '/../vendor/autoload.php';

$loader->addPsr4('Fib\\AuditTrail\\', __DIR__ . '/../src/');
$loader->addPsr4('Fib\\AuditTrail\\Tests\\', __DIR__ . '/');
