<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Whmcs;

use HiTechCloud\Reseller\ApiError;
use HiTechCloud\Reseller\Lifecycle;
use HiTechCloud\Reseller\StatusMap;

/**
 * Daily cron (DailyCronJob hook). For every linked service it records the upstream status and
 * next due date, then — only where the reseller enabled it in the addon settings —
 *   sync_next_due     copies the upstream next due date onto the WHMCS service;
 *   mirror_cancelled  marks the WHMCS service Cancelled when upstream is Cancelled/Terminated
 *                     (never Terminated: that runs module commands and cannot be undone);
 *   sync_prices       re-prices imported products from the catalogue.
 * Upstream due dates earlier than the local ones are always logged: that is when a customer
 * who has paid the reseller can still be suspended upstream.
 */
final class Sync
{
    /**
     * @param list<string> $modules server module names to re-price
     * @return array{checked: int, changed: int, warnings: list<string>, errors: list<string>, prices: int}
     */
    public static function run(array $modules = []): array
    {
        $out = ['checked' => 0, 'changed' => 0, 'warnings' => [], 'errors' => [], 'prices' => 0];
        if (!Settings::credentials()->isConfigured()) {
            $out['errors'][] = 'API token not configured';

            return $out;
        }
        $api = ClientFactory::fromSettings();
        $env = $api->environment()->name();
        $life = new Lifecycle($api);
        foreach (Links::linkedServices($env, max(1, (int) Settings::get('sync_batch'))) as $link) {
            $serviceId = (int) $link['local_id'];
            $remoteId = (int) $link['remote_id'];
            try {
                $snap = $life->snapshot($remoteId);
            } catch (ApiError $e) {
                if ($e->kind() === ApiError::KIND_RATE_LIMIT) {
                    $out['errors'][] = 'rate limited — stopping, the rest is synced next run';
                    break;
                }
                $out['errors'][] = 'service #' . $serviceId . ': ' . $e->getMessage();
                continue;
            }
            $out['checked']++;
            Links::save(Links::SERVICE, $serviceId, $env, [
                'remote_status' => $snap['status'] ?? $snap['upstream_status'],
                'remote_next_due' => $snap['next_due'],
                'last_sync' => Db::now(),
            ]);
            $local = Db::one('SELECT id, userid, domainstatus, nextduedate FROM tblhosting WHERE id = ?', [$serviceId]);
            if ($local === null) {
                continue;
            }
            $update = [];
            if ($snap['next_due'] !== null && !empty($local['nextduedate']) && $snap['next_due'] < (string) $local['nextduedate']) {
                $out['warnings'][] = sprintf('service #%d: upstream due %s is before local due %s', $serviceId, $snap['next_due'], $local['nextduedate']);
            }
            if (Settings::bool('sync_next_due') && $snap['next_due'] !== null && $snap['next_due'] !== (string) $local['nextduedate']) {
                $update['nextduedate'] = $snap['next_due'];
            }
            if (Settings::bool('mirror_cancelled') && StatusMap::isFinal($snap['status']) && in_array($local['domainstatus'], ['Active', 'Suspended'], true)) {
                $update['status'] = 'Cancelled';
            } elseif (StatusMap::isFinal($snap['status']) && in_array($local['domainstatus'], ['Active', 'Suspended'], true)) {
                $out['warnings'][] = sprintf('service #%d: upstream #%d is %s but the WHMCS service is %s', $serviceId, $remoteId, $snap['upstream_status'], $local['domainstatus']);
            }
            if ($update !== [] && function_exists('localAPI')) {
                $res = \localAPI('UpdateClientProduct', ['serviceid' => $serviceId] + $update);
                if (($res['result'] ?? '') === 'success') {
                    $out['changed']++;
                } else {
                    $out['errors'][] = 'service #' . $serviceId . ': UpdateClientProduct ' . ($res['message'] ?? 'failed');
                }
            }
        }
        if (Settings::bool('sync_prices') && $modules !== []) {
            try {
                $out['prices'] = (new ProductImporter($api, Settings::pricing(), (int) Settings::get('currency_id'), Settings::float('exchange_rate')))->refreshPrices($modules);
            } catch (ApiError $e) {
                $out['errors'][] = 'prices: ' . $e->getMessage();
            }
        }
        foreach (array_merge($out['warnings'], $out['errors']) as $line) {
            if (function_exists('logActivity')) {
                \logActivity('HiTechCloud sync: ' . $line);
            }
        }
        Settings::set('last_sync', Db::now() . ' ' . json_encode(['checked' => $out['checked'], 'changed' => $out['changed'], 'warnings' => count($out['warnings']), 'errors' => count($out['errors']), 'prices' => $out['prices']]));

        return $out;
    }

    /**
     * Server modules of this kit installed in this WHMCS.
     *
     * @return list<string>
     */
    public static function installedModules(): array
    {
        $out = [];
        foreach (Db::all("SELECT DISTINCT servertype FROM tblproducts WHERE SUBSTR(servertype, 1, 12) = 'hitechcloud_'") as $row) {
            $out[] = (string) $row['servertype'];
        }

        return $out;
    }
}
