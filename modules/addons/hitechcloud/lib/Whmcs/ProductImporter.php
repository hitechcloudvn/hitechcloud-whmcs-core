<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Whmcs;

use HiTechCloud\Reseller\ApiClient;
use HiTechCloud\Reseller\BillingCycle;
use HiTechCloud\Reseller\Catalog;
use HiTechCloud\Reseller\Pricing;

/**
 * Imports upstream products into WHMCS and keeps their prices in step.
 *
 *  - Matching is by (servertype, configoption1 = upstream product ID), never by name, so a
 *    rename upstream does not create a duplicate and running the import twice only updates prices.
 *  - New products are created HIDDEN through the official localAPI AddProduct; the reseller
 *    reviews them before selling.
 *  - Upstream prices are in the reseller account currency; `exchange_rate` converts them into
 *    the chosen WHMCS currency before the markup. 4/5-year and hourly prices have no WHMCS column
 *    and are reported in the result instead of being dropped silently.
 */
final class ProductImporter
{
    private ApiClient $api;
    private Pricing $pricing;
    private int $currencyId;
    private float $rate;

    public function __construct(ApiClient $api, Pricing $pricing, int $currencyId, float $rate = 1.0)
    {
        $this->api = $api;
        $this->pricing = $pricing;
        $this->currencyId = $currencyId;
        $this->rate = $rate > 0 ? $rate : 1.0;
    }

    /**
     * @param list<int> $productIds upstream product IDs to import
     * @return array{created: list<string>, updated: list<string>, skipped: list<string>}
     */
    public function import(array $productIds, int $groupId, string $module): array
    {
        $want = array_flip($productIds);
        $result = ['created' => [], 'updated' => [], 'skipped' => []];
        foreach ((new Catalog($this->api))->allProducts() as $p) {
            if (!isset($want[$p['id']])) {
                continue;
            }
            unset($want[$p['id']]);
            $prices = $this->whmcsPrices($p['prices'], $result['skipped'], $p['name']);
            $existing = Db::one('SELECT id FROM tblproducts WHERE servertype = ? AND configoption1 = ?', [$module, (string) $p['id']]);
            if ($existing !== null) {
                $this->writePricing((int) $existing['id'], $prices);
                $result['updated'][] = $p['name'] . ' (#' . $p['id'] . ')';
                continue;
            }
            $localId = $this->addProduct($p, $groupId, $module, $prices);
            $result['created'][] = $p['name'] . ' (#' . $p['id'] . ' → WHMCS #' . $localId . ', hidden)';
        }
        foreach (array_keys($want) as $missing) {
            $result['skipped'][] = 'upstream product #' . $missing . ' not found in the catalogue';
        }

        return $result;
    }

    /**
     * Re-price every product already imported for one of the given modules.
     *
     * @param list<string> $modules
     * @return int number of products updated
     */
    public function refreshPrices(array $modules): int
    {
        if ($modules === []) {
            return 0;
        }
        $place = implode(',', array_fill(0, count($modules), '?'));
        $local = [];
        foreach (Db::all('SELECT id, configoption1 FROM tblproducts WHERE servertype IN (' . $place . ')', $modules) as $row) {
            if (ctype_digit((string) $row['configoption1'])) {
                $local[(int) $row['configoption1']][] = (int) $row['id'];
            }
        }
        if ($local === []) {
            return 0;
        }
        $n = 0;
        $ignored = [];
        foreach ((new Catalog($this->api))->allProducts() as $p) {
            foreach ($local[$p['id']] ?? [] as $pid) {
                $this->writePricing($pid, $this->whmcsPrices($p['prices'], $ignored, $p['name']));
                $n++;
            }
        }

        return $n;
    }

    /**
     * @param array<string, array{price: float, setup: float}> $prices
     * @param list<string> $skipped
     * @return array<string, float> WHMCS tblpricing columns
     */
    public function whmcsPrices(array $prices, array &$skipped, string $name): array
    {
        $out = [];
        foreach (BillingCycle::WHMCS_COLUMNS as $code => $column) {
            $out[$column] = -1.0;
            $out[$column[0] . 'setupfee'] = 0.0;
        }
        foreach ($prices as $code => $p) {
            if (!isset(BillingCycle::WHMCS_COLUMNS[$code])) {
                $skipped[] = $name . ': ' . BillingCycle::name($code) . ' price has no WHMCS column';
                continue;
            }
            $column = BillingCycle::WHMCS_COLUMNS[$code];
            $out[$column] = $this->pricing->sell($p['price'] * $this->rate);
            $out[$column[0] . 'setupfee'] = $this->pricing->sell($p['setup'] * $this->rate);
        }

        return $out;
    }

    /**
     * @param array{id: int, name: string, category: string, description: string} $p
     * @param array<string, float> $prices
     */
    private function addProduct(array $p, int $groupId, string $module, array $prices): int
    {
        $pricing = [];
        foreach (BillingCycle::WHMCS_COLUMNS as $column) {
            $pricing[$this->currencyId][$column] = $prices[$column];
            $pricing[$this->currencyId][$column[0] . 'setupfee'] = $prices[$column[0] . 'setupfee'];
        }
        $res = \localAPI('AddProduct', [
            'type' => 'other',
            'gid' => $groupId,
            'name' => $p['name'],
            'description' => strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $p['description'])),
            'module' => $module,
            'paytype' => 'recurring',
            'hidden' => true,
            'autosetup' => 'payment',
            'pricing' => $pricing,
        ]);
        if (($res['result'] ?? '') !== 'success' || empty($res['pid'])) {
            throw new \RuntimeException('AddProduct failed for upstream #' . $p['id'] . ': ' . ($res['message'] ?? 'unknown error'));
        }
        $pid = (int) $res['pid'];
        Db::exec('UPDATE tblproducts SET configoption1 = ?, servertype = ? WHERE id = ?', [(string) $p['id'], $module, $pid]);
        $this->writePricing($pid, $prices);

        return $pid;
    }

    /** @param array<string, float> $prices */
    private function writePricing(int $productId, array $prices): void
    {
        $cols = array_keys($prices);
        $row = Db::one('SELECT id FROM tblpricing WHERE type = ? AND relid = ? AND currency = ?', ['product', $productId, $this->currencyId]);
        if ($row === null) {
            Db::exec('INSERT INTO tblpricing (type, currency, relid, ' . implode(', ', $cols) . ') VALUES (?, ?, ?' . str_repeat(', ?', count($cols)) . ')', array_merge(['product', $this->currencyId, $productId], array_values($prices)));

            return;
        }
        $set = implode(', ', array_map(static fn (string $c): string => $c . ' = ?', $cols));
        Db::exec('UPDATE tblpricing SET ' . $set . ' WHERE id = ?', array_merge(array_values($prices), [(int) $row['id']]));
    }
}
