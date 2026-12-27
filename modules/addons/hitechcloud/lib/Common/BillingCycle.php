<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * Billing period codes. Upstream (HostBill) uses short codes in order forms and long names in
 * service records; WHMCS and HostBill resellers use their own names. Periods a platform cannot
 * store (4/5-year, hourly) are reported, never silently mapped onto a different period.
 */
final class BillingCycle
{
    /** upstream code => [months, canonical name] */
    public const CODES = [
        'h' => [0, 'Hourly'],
        'd' => [0, 'Daily'],
        'w' => [0, 'Weekly'],
        'm' => [1, 'Monthly'],
        'q' => [3, 'Quarterly'],
        's' => [6, 'Semi-Annually'],
        'a' => [12, 'Annually'],
        'b' => [24, 'Biennially'],
        't' => [36, 'Triennially'],
        'p4' => [48, 'Quadrennially'],
        'p5' => [60, 'Quinquennially'],
    ];

    /** WHMCS tblpricing column per upstream code. */
    public const WHMCS_COLUMNS = [
        'm' => 'monthly',
        'q' => 'quarterly',
        's' => 'semiannually',
        'a' => 'annually',
        'b' => 'biennially',
        't' => 'triennially',
    ];

    /** Upstream code from anything a platform may hand us ("Monthly", "annually", "Semi-Annually", "m"). */
    public static function code(string $value): ?string
    {
        $v = strtolower(trim($value));
        if (isset(self::CODES[$v])) {
            return $v;
        }
        $v = str_replace([' ', '_', '-'], '', $v);
        $aliases = [
            'hourly' => 'h', 'daily' => 'd', 'weekly' => 'w', 'monthly' => 'm', 'quarterly' => 'q',
            'semiannually' => 's', 'semiannual' => 's', 'annually' => 'a', 'annual' => 'a', 'yearly' => 'a',
            'biennially' => 'b', 'triennially' => 't', 'quadrennially' => 'p4', 'quinquennially' => 'p5',
            'onetime' => 'free', 'free' => 'free',
        ];
        $code = $aliases[$v] ?? null;

        return $code === 'free' ? null : $code;
    }

    public static function name(string $code): string
    {
        return self::CODES[$code][1] ?? $code;
    }

    public static function months(string $code): int
    {
        return self::CODES[$code][0] ?? 0;
    }
}
