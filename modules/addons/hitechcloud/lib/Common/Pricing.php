<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * Sell price = cost × (1 + markup%) + fixed, rounded up to a step (VND resellers usually round
 * to 1,000). Rounding is always upward so a markup can never become a loss.
 */
final class Pricing
{
    private float $markupPercent;
    private float $fixed;
    private float $roundTo;

    public function __construct(float $markupPercent = 0.0, float $fixed = 0.0, float $roundTo = 0.0)
    {
        if ($markupPercent < -100.0) {
            throw new \InvalidArgumentException('markup cannot be below -100%');
        }
        $this->markupPercent = $markupPercent;
        $this->fixed = $fixed;
        $this->roundTo = max(0.0, $roundTo);
    }

    public function sell(float $cost): float
    {
        if ($cost <= 0.0) {
            return 0.0;
        }
        $price = $cost * (1 + $this->markupPercent / 100) + $this->fixed;
        if ($this->roundTo > 0.0) {
            $price = ceil(round($price / $this->roundTo, 6)) * $this->roundTo;
        }

        return round($price, 2);
    }

    public function markupPercent(): float
    {
        return $this->markupPercent;
    }
}
