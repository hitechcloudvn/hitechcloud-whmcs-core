<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/** What came back from an upstream order (product, domain or certificate). */
final class OrderResult
{
    public ?int $orderNumber;
    public ?int $invoiceId;
    /** Upstream service (or domain) ID of the first item; null if the response did not name one. */
    public ?int $itemId;
    public ?string $total;
    /** @var array<mixed> */
    public array $raw;

    /** @param array<mixed> $raw */
    private function __construct(?int $orderNumber, ?int $invoiceId, ?int $itemId, ?string $total, array $raw)
    {
        $this->orderNumber = $orderNumber;
        $this->invoiceId = $invoiceId;
        $this->itemId = $itemId;
        $this->total = $total;
        $this->raw = $raw;
    }

    /** @param array<mixed> $res */
    public static function fromResponse(array $res): self
    {
        $order = $res['order_num'] ?? (is_array($res['order_num_list'] ?? null) ? reset($res['order_num_list']) : null);
        $invoice = $res['invoice_id'] ?? null;
        $item = null;
        foreach ((array) ($res['items'] ?? []) as $i) {
            if (is_array($i) && isset($i['id']) && is_numeric($i['id'])) {
                $item = (int) $i['id'];
                break;
            }
        }
        $total = isset($res['total']) && is_scalar($res['total']) ? (string) $res['total'] : null;

        return new self(
            is_numeric($order) ? (int) $order : null,
            is_numeric($invoice) && (int) $invoice > 0 ? (int) $invoice : null,
            $item,
            $total,
            $res
        );
    }
}
