<?php

/**
 * Hooks of the HiTechCloud Reseller addon (WHMCS loads this file while the addon is active).
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/bootstrap.php';

add_hook('DailyCronJob', 1, static function (array $vars): void {
    try {
        \HiTechCloud\Reseller\Whmcs\Sync::run(\HiTechCloud\Reseller\Whmcs\Sync::installedModules());
    } catch (\Throwable $e) {
        logActivity('HiTechCloud sync failed: ' . $e->getMessage());
    }
});
