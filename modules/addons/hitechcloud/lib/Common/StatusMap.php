<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * Upstream status words → the neutral set both billing platforms share. Unknown words map to
 * null so callers leave local state alone instead of guessing (a wrong "Terminated" is not
 * reversible; an unchanged status is).
 */
final class StatusMap
{
    public const PENDING = 'Pending';
    public const ACTIVE = 'Active';
    public const SUSPENDED = 'Suspended';
    public const TERMINATED = 'Terminated';
    public const CANCELLED = 'Cancelled';
    public const FRAUD = 'Fraud';

    public const DOMAIN_PENDING = 'Pending';
    public const DOMAIN_PENDING_REGISTRATION = 'Pending Registration';
    public const DOMAIN_PENDING_TRANSFER = 'Pending Transfer';
    public const DOMAIN_ACTIVE = 'Active';
    public const DOMAIN_EXPIRED = 'Expired';
    public const DOMAIN_CANCELLED = 'Cancelled';
    public const DOMAIN_TRANSFERRED_AWAY = 'Transferred Away';
    public const DOMAIN_REDEMPTION = 'Redemption';
    public const DOMAIN_FRAUD = 'Fraud';

    private const SERVICE = [
        'pending' => self::PENDING,
        'active' => self::ACTIVE,
        'suspended' => self::SUSPENDED,
        'terminated' => self::TERMINATED,
        'cancelled' => self::CANCELLED,
        'canceled' => self::CANCELLED,
        'fraud' => self::FRAUD,
    ];

    private const DOMAIN = [
        'pending' => self::DOMAIN_PENDING,
        'pending registration' => self::DOMAIN_PENDING_REGISTRATION,
        'pending transfer' => self::DOMAIN_PENDING_TRANSFER,
        'active' => self::DOMAIN_ACTIVE,
        'expired' => self::DOMAIN_EXPIRED,
        'grace' => self::DOMAIN_EXPIRED,
        'redemption' => self::DOMAIN_REDEMPTION,
        'cancelled' => self::DOMAIN_CANCELLED,
        'canceled' => self::DOMAIN_CANCELLED,
        'transferred away' => self::DOMAIN_TRANSFERRED_AWAY,
        'transferredout' => self::DOMAIN_TRANSFERRED_AWAY,
        'transferred out' => self::DOMAIN_TRANSFERRED_AWAY,
        'fraud' => self::DOMAIN_FRAUD,
    ];

    public static function service(?string $upstream): ?string
    {
        return self::SERVICE[strtolower(trim((string) $upstream))] ?? null;
    }

    public static function domain(?string $upstream): ?string
    {
        return self::DOMAIN[strtolower(trim((string) $upstream))] ?? null;
    }

    /** A service that will not come back without a new order. */
    public static function isFinal(?string $neutral): bool
    {
        return in_array($neutral, [self::TERMINATED, self::CANCELLED, self::FRAUD], true);
    }

    /**
     * What WHMCS's registrar Sync expects, from an upstream domain record.
     *
     * @return array{active: bool, expired: bool, transferredAway: bool, cancelled: bool}
     */
    public static function domainFlags(?string $upstream): array
    {
        $s = self::domain($upstream);

        return [
            'active' => $s === self::DOMAIN_ACTIVE,
            'expired' => in_array($s, [self::DOMAIN_EXPIRED, self::DOMAIN_REDEMPTION], true),
            'transferredAway' => $s === self::DOMAIN_TRANSFERRED_AWAY,
            'cancelled' => $s === self::DOMAIN_CANCELLED,
        ];
    }
}
