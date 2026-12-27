<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * Read-only view of what the reseller account can buy, normalised for importers:
 *   product: ['id' => int, 'name' => string, 'category' => string, 'category_id' => int,
 *             'description' => string, 'prices' => [code => ['price' => float, 'setup' => float]]]
 * Prices are the reseller's cost in the account currency (VND for most accounts).
 */
final class Catalog
{
    private ApiClient $api;

    public function __construct(ApiClient $api)
    {
        $this->api = $api;
    }

    /**
     * Categories and their subcategories, flattened (products live mostly in subcategories,
     * e.g. "Cloud Service" → "Cloud Server 2026"). A subcategory name is "Parent / Child".
     *
     * @return list<array{id: int, name: string, slug: string}>
     */
    public function categories(): array
    {
        $res = $this->api->run('GET /category', fn ($sdk) => $sdk->cart->listCategories());
        $out = [];
        $seen = [];
        $walk = static function (array $list, string $prefix) use (&$walk, &$out, &$seen): void {
            foreach ($list as $c) {
                if (!is_array($c) || !isset($c['id']) || isset($seen[(int) $c['id']])) {
                    continue;
                }
                $seen[(int) $c['id']] = true;
                $name = trim((string) ($c['name'] ?? ''));
                $full = $prefix === '' ? $name : $prefix . ' / ' . $name;
                $out[] = ['id' => (int) $c['id'], 'name' => $full, 'slug' => (string) ($c['slug'] ?? '')];
                if (!empty($c['subcategories']) && is_array($c['subcategories'])) {
                    $walk($c['subcategories'], $full);
                }
            }
        };
        $walk((array) ($res['categories'] ?? []), '');

        return $out;
    }

    /** @return list<array{id: int, name: string, category: string, category_id: int, description: string, prices: array<string, array{price: float, setup: float}>}> */
    public function products(int $categoryId, string $categoryName = ''): array
    {
        $res = $this->api->run('GET /category/' . $categoryId . '/product', fn ($sdk) => $sdk->cart->listProducts($categoryId));
        $out = [];
        foreach ((array) ($res['products'] ?? []) as $p) {
            if (!is_array($p) || !isset($p['id'])) {
                continue;
            }
            $out[] = [
                'id' => (int) $p['id'],
                'name' => trim((string) ($p['name'] ?? '')),
                'category' => $categoryName,
                'category_id' => $categoryId,
                'description' => (string) ($p['description'] ?? ''),
                'prices' => self::periods((array) ($p['periods'] ?? [])),
            ];
        }

        return $out;
    }

    /**
     * Every product of every category (one call per category).
     *
     * @param list<int> $onlyCategories empty = all
     * @return list<array{id: int, name: string, category: string, category_id: int, description: string, prices: array<string, array{price: float, setup: float}>}>
     */
    public function allProducts(array $onlyCategories = []): array
    {
        $out = [];
        foreach ($this->categories() as $c) {
            if ($onlyCategories !== [] && !in_array($c['id'], $onlyCategories, true)) {
                continue;
            }
            foreach ($this->products($c['id'], $c['name']) as $p) {
                $out[] = $p;
            }
        }

        return $out;
    }

    /**
     * Order form of one product (cycles, configurable options, addons).
     *
     * @return array<mixed>
     */
    public function productForm(int $productId): array
    {
        $res = $this->api->run('GET /order/' . $productId, fn ($sdk) => $sdk->cart->getProduct($productId));

        return is_array($res['product'] ?? null) ? $res['product'] : [];
    }

    /**
     * TLD price list: ['.com' => ['id' => int, 'periods' => [years => ['register' => f, 'transfer' => f, 'renew' => f, 'redemption' => f]]]]
     *
     * @return array<string, array{id: int, periods: array<int, array{register: float, transfer: float, renew: float, redemption: float}>}>
     */
    public function tlds(): array
    {
        $res = $this->api->get('/domain/order');
        $out = [];
        foreach ((array) ($res['tlds'] ?? []) as $t) {
            if (!is_array($t) || empty($t['tld'])) {
                continue;
            }
            $tld = '.' . ltrim(strtolower((string) $t['tld']), '.');
            $periods = self::tldPeriods((array) ($t['periods'] ?? []));
            $out[$tld] = ['id' => (int) ($t['id'] ?? 0), 'periods' => $periods];
        }

        return $out;
    }

    /**
     * Normalise TLD periods (as in GET /domain/order and POST /domain/lookup) by number of years.
     *
     * @param array<int|string, mixed> $list
     * @return array<int, array{register: float, transfer: float, renew: float, redemption: float}>
     */
    public static function tldPeriods(array $list): array
    {
        $periods = [];
        foreach ($list as $p) {
            if (!is_array($p) || !isset($p['period'])) {
                continue;
            }
            $years = (int) $p['period'];
            if ($years < 1 || $years > 10) {
                continue;
            }
            $periods[$years] = [
                'register' => self::num($p['register'] ?? 0),
                'transfer' => self::num($p['transfer'] ?? 0),
                'renew' => self::num($p['renew'] ?? 0),
                'redemption' => self::num($p['redemption'] ?? 0),
            ];
        }
        ksort($periods);

        return $periods;
    }

    /**
     * SSL products: [['id' => int, 'name' => string, 'category' => string, 'prices' => [years => ['price' => f, 'renew' => f]]]]
     *
     * @return list<array{id: int, name: string, category: string, prices: array<int, array{price: float, renew: float}>}>
     */
    public function certificates(): array
    {
        $res = $this->api->get('/certificate/order');
        $out = [];
        foreach ((array) ($res['products'] ?? []) as $p) {
            if (!is_array($p) || !isset($p['id'])) {
                continue;
            }
            $prices = [];
            foreach ((array) ($p['periods'] ?? []) as $period) {
                if (is_array($period) && isset($period['years'])) {
                    $prices[(int) $period['years']] = ['price' => self::num($period['price'] ?? 0), 'renew' => self::num($period['renew'] ?? ($period['price'] ?? 0))];
                }
            }
            $out[] = ['id' => (int) $p['id'], 'name' => (string) ($p['name'] ?? ''), 'category' => (string) ($p['category'] ?? 'SSL Certificates'), 'prices' => $prices];
        }

        return $out;
    }

    /**
     * @param array<mixed> $periods
     * @return array<string, array{price: float, setup: float}>
     */
    public static function periods(array $periods): array
    {
        $out = [];
        foreach ($periods as $p) {
            if (!is_array($p)) {
                continue;
            }
            $code = BillingCycle::code((string) ($p['value'] ?? $p['title'] ?? ''));
            if ($code === null) {
                continue;
            }
            $out[$code] = ['price' => self::num($p['price'] ?? 0), 'setup' => self::num($p['setup'] ?? 0)];
        }

        return $out;
    }

    /** @param mixed $v */
    private static function num($v): float
    {
        if (is_string($v)) {
            $v = str_replace([',', ' '], ['', ''], $v);
        }

        return is_numeric($v) ? (float) $v : 0.0;
    }
}
