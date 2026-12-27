<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * Where API calls go: production (real orders, real money) or OTE (sandbox: real reads,
 * every write is simulated by the gateway and answered with fake IDs in 700000000-799999999).
 */
final class Environment
{
    public const PRODUCTION = 'production';
    public const OTE = 'ote';

    public const PRODUCTION_URL = 'https://api.hitechcloud.vn/api';
    public const OTE_URL = 'https://ote.hitechcloud.vn/api';

    /** First and last ID the OTE gateway hands out for simulated objects. */
    public const OTE_ID_MIN = 700000000;
    public const OTE_ID_MAX = 799999999;

    private string $name;

    private function __construct(string $name)
    {
        $this->name = $name;
    }

    public static function production(): self
    {
        return new self(self::PRODUCTION);
    }

    public static function ote(): self
    {
        return new self(self::OTE);
    }

    /**
     * Accepts "production", "ote", "sandbox", "test", a host name or a URL. Anything that is not
     * clearly OTE resolves to production, so a typo can never send real orders to a sandbox the
     * reseller believes is production — it is the other way round that matters and it is explicit.
     */
    public static function fromString(?string $value): self
    {
        $v = strtolower(trim((string) $value));
        if ($v === '') {
            return self::production();
        }
        if (in_array($v, ['ote', 'sandbox', 'test', 'testing'], true) || str_contains($v, 'ote.hitechcloud.vn')) {
            return self::ote();
        }

        return self::production();
    }

    public function name(): string
    {
        return $this->name;
    }

    public function isOte(): bool
    {
        return $this->name === self::OTE;
    }

    public function baseUrl(): string
    {
        return $this->isOte() ? self::OTE_URL : self::PRODUCTION_URL;
    }

    public function label(): string
    {
        return $this->isOte() ? 'OTE (sandbox)' : 'Production';
    }

    /** True when the ID is one the OTE gateway simulated (never a real upstream object). */
    public static function isOteId(int $id): bool
    {
        return $id >= self::OTE_ID_MIN && $id <= self::OTE_ID_MAX;
    }
}
