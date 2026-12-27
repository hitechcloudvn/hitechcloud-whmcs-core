<?php

declare(strict_types=1);

define('HITECHCLOUD_RESELLER_TESTING', true);

$root = dirname(__DIR__);
require $root . '/modules/addons/hitechcloud/vendor/autoload.php';
require $root . '/stubs/whmcs.php';
require __DIR__ . '/Support/WhmcsDb.php';
require __DIR__ . '/Support/MockApi.php';
require __DIR__ . '/Support/TestGroup.php';
