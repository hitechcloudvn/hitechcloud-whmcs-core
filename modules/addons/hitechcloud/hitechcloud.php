<?php

/**
 * HiTechCloud Reseller — WHMCS addon (core). Holds the shared API client, settings, encrypted
 * token storage, product import and the daily sync. Install this first, then the
 * hitechcloud_* provisioning modules and the hitechcloud registrar.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/bootstrap.php';

use HiTechCloud\Reseller\Whmcs\AdminPage;
use HiTechCloud\Reseller\Whmcs\Db;

/** @return array<string, mixed> */
function hitechcloud_config(): array
{
    return [
        'name' => 'HiTechCloud Reseller',
        'description' => 'Resell my.hitechcloud.vn services and domains through the HiTechCloud User API (production or OTE sandbox): encrypted API token, product and price import with markup, daily status / due date / price sync.',
        'version' => HITECHCLOUD_RESELLER_CORE,
        'author' => 'HiTechCloud',
        'language' => 'english',
        'fields' => [],
    ];
}

/** @return array{status: string, description: string} */
function hitechcloud_activate(): array
{
    try {
        Db::install();

        return ['status' => 'success', 'description' => 'Tables created. Open Addons → HiTechCloud Reseller → Settings, choose OTE to test first, and paste a personal access token.'];
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => 'Could not create tables: ' . $e->getMessage()];
    }
}

/** @return array{status: string, description: string} */
function hitechcloud_deactivate(): array
{
    // Links and settings are kept: deactivating must not orphan upstream services.
    return ['status' => 'success', 'description' => 'Deactivated. Tables mod_hitechcloud_settings and mod_hitechcloud_links are kept.'];
}

/** @param array<string, mixed> $vars */
function hitechcloud_upgrade(array $vars): void
{
    Db::install();
}

/** @param array<string, mixed> $vars */
function hitechcloud_output(array $vars): void
{
    echo (new AdminPage((string) ($vars['modulelink'] ?? 'addonmodules.php?module=hitechcloud')))->render();
}
