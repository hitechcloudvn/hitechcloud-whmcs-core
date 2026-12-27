<?php

/**
 * HiTechCloud Reseller core for WHMCS — loaded by the addon and by every hitechcloud_* module.
 * Safe to include many times.
 */

if (!defined('WHMCS') && !defined('HITECHCLOUD_RESELLER_TESTING')) {
    die('This file cannot be accessed directly');
}

if (!defined('HITECHCLOUD_RESELLER_CORE')) {
    define('HITECHCLOUD_RESELLER_CORE', '0.1.0');
    $hitechcloudAutoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($hitechcloudAutoload)) {
        throw new RuntimeException('HiTechCloud Reseller core: vendor/ is missing. Install the release zip, or run "composer install --no-dev" in the core repository.');
    }
    require_once $hitechcloudAutoload;
    unset($hitechcloudAutoload);
}

if (!function_exists('hitechcloud_reseller_server_module')) {
    /**
     * One ServerModule per group, shared by all calls in a request.
     */
    function hitechcloud_reseller_server_module(\HiTechCloud\Reseller\ServiceGroup $group): \HiTechCloud\Reseller\Whmcs\ServerModule
    {
        static $modules = [];

        return $modules[$group->slug()] ??= new \HiTechCloud\Reseller\Whmcs\ServerModule($group);
    }
}
