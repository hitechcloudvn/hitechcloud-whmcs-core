<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * Platform-neutral service lifecycle on the User API. The platform glue (WHMCS / HostBill)
 * converts its own parameters into these calls and stores the returned IDs.
 *
 * What the User API does NOT offer to a customer account, and how this class answers:
 *   suspend / unsuspend   — no route: callers suspend locally (see SuspendPolicy).
 *   terminate             — only a cancellation REQUEST (immediate or end of period).
 *   change package        — upgrade request on the routes the service lists, otherwise refused.
 */
class Lifecycle
{
    private ApiClient $api;

    public function __construct(ApiClient $api)
    {
        $this->api = $api;
    }

    /**
     * @param array<string, mixed> $custom configurable options in upstream form (custom[<id>] => value)
     */
    public function orderProduct(int $productId, string $cycleCode, ?string $domain = null, array $custom = [], ?string $promoCode = null, ?int $payMethod = null): OrderResult
    {
        if ($productId <= 0) {
            throw ApiError::config('upstream product ID is not set on this product (module setting "Upstream product ID")');
        }
        $body = ['cycle' => $cycleCode];
        if ($domain !== null && $domain !== '') {
            $body['domain'] = $domain;
        }
        if ($custom !== []) {
            $body['custom'] = $custom;
        }
        if ($promoCode !== null && $promoCode !== '') {
            $body['promocode'] = $promoCode;
        }
        if ($payMethod !== null && $payMethod > 0) {
            $body['pay_method'] = $payMethod;
        }
        $res = $this->api->run('POST /order/' . $productId, fn ($sdk) => $sdk->cart->configureProduct($productId, $body), $body);

        return OrderResult::fromResponse($res);
    }

    /**
     * Pay an upstream invoice from the reseller account credit. Returns null when paid, or the
     * reason it was not (e.g. not enough credit) — the order itself stays valid either way.
     */
    public function payFromCredit(int $invoiceId): ?string
    {
        try {
            $this->api->run('POST /invoice/' . $invoiceId . '/credit', fn ($sdk) => $sdk->billing->applyCredit($invoiceId, []));

            return null;
        } catch (ApiError $e) {
            if (in_array($e->kind(), [ApiError::KIND_BODY, ApiError::KIND_HTTP], true)) {
                return $e->getMessage();
            }
            throw $e;
        }
    }

    /** @return array<mixed> the `service` record */
    public function service(int $serviceId): array
    {
        $res = $this->api->run('GET /service/' . $serviceId, fn ($sdk) => $sdk->services->get($serviceId));

        return is_array($res['service'] ?? null) ? $res['service'] : [];
    }

    /** @return list<array<mixed>> every service of the reseller account */
    public function services(): array
    {
        $res = $this->api->run('GET /service', fn ($sdk) => $sdk->services->list());

        return array_values(array_filter((array) ($res['services'] ?? []), 'is_array'));
    }

    public function cancel(int $serviceId, bool $immediate, string $reason): void
    {
        $body = ['immediate' => $immediate, 'reason' => $reason !== '' ? $reason : 'Cancelled by reseller'];
        $this->api->run('POST /service/' . $serviceId . '/cancel', fn ($sdk) => $sdk->services->cancel($serviceId, $body), $body);
    }

    /** Generate (and optionally pay) the upstream renewal invoice. Returns the invoice ID if any. */
    public function renew(int $serviceId): ?int
    {
        $res = $this->api->run('POST /service/' . $serviceId . '/renew', fn ($sdk) => $sdk->services->renew($serviceId));
        $id = $res['invoice_id'] ?? null;

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * Request a package change to another upstream product. Refused (never faked) when the
     * service does not list the target product among its upgrade options.
     */
    public function changeProduct(int $serviceId, int $targetProductId, ?string $cycleCode = null): void
    {
        $options = $this->api->run('GET /service/' . $serviceId . '/upgrade', fn ($sdk) => $sdk->cloudVm->getUpgrade($serviceId));
        if (!self::containsProduct($options, $targetProductId)) {
            throw ApiError::unsupported(sprintf('upstream service #%d does not offer product #%d as an upgrade/downgrade; change it in my.hitechcloud.vn or open a ticket', $serviceId, $targetProductId));
        }
        $body = ['package' => $targetProductId, 'send' => true];
        if ($cycleCode !== null) {
            $body['cycle'] = $cycleCode;
        }
        $this->api->run('POST /service/' . $serviceId . '/upgrade', fn ($sdk) => $sdk->cloudVm->upgrade($serviceId, $body), $body);
    }

    /** @param mixed $tree */
    public static function containsProduct($tree, int $productId, int $depth = 0): bool
    {
        if (!is_array($tree) || $depth > 6) {
            return false;
        }
        foreach ($tree as $key => $value) {
            if (in_array((string) $key, ['id', 'product_id', 'package_id'], true) && is_numeric($value) && (int) $value === $productId) {
                return true;
            }
            if (is_array($value) && self::containsProduct($value, $productId, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Neutral status + next due date of one upstream service, for cron sync.
     *
     * @return array{status: ?string, upstream_status: string, next_due: ?string, total: ?string, billingcycle: string}
     */
    public function snapshot(int $serviceId): array
    {
        $s = $this->service($serviceId);
        $due = isset($s['next_due']) && is_string($s['next_due']) && preg_match('/^\d{4}-\d{2}-\d{2}/', $s['next_due']) && !str_starts_with($s['next_due'], '0000')
            ? substr($s['next_due'], 0, 10)
            : null;

        return [
            'status' => StatusMap::service((string) ($s['status'] ?? '')),
            'upstream_status' => (string) ($s['status'] ?? ''),
            'next_due' => $due,
            'total' => isset($s['total']) && is_scalar($s['total']) ? (string) $s['total'] : null,
            'billingcycle' => (string) ($s['billingcycle'] ?? ''),
        ];
    }
}
