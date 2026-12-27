<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * Removes secrets from anything that is about to be written to a log. Keys are matched by name
 * (case-insensitive, substring), values by known token prefixes, so a token pasted into an
 * unexpected field is still caught.
 */
final class Redactor
{
    private const KEYS = ['password', 'passwd', 'secret', 'token', 'refresh', 'authorization', 'api_key', 'apikey', 'epp', 'auth_code', 'authcode', 'transfersecret', 'privatekey', 'private_key', 'mfa_token', 'code', 'rootpassword', 'credentials', 'secret_key', 'access_key'];
    private const VALUE_PATTERN = '/\b(hbuat_|hbote_|hcr_|eyJ)[A-Za-z0-9._\-]{6,}/';
    public const MASK = '***';

    /**
     * @param mixed $data
     * @return mixed
     */
    public static function redact($data, int $depth = 0)
    {
        if ($depth > 12) {
            return self::MASK;
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                $out[$k] = is_string($k) && self::isSecretKey($k) && $v !== null && $v !== '' && !is_array($v)
                    ? self::MASK
                    : self::redact($v, $depth + 1);
            }

            return $out;
        }
        if (is_string($data)) {
            return (string) preg_replace(self::VALUE_PATTERN, '$1' . self::MASK, $data);
        }

        return $data;
    }

    public static function isSecretKey(string $key): bool
    {
        $k = strtolower($key);
        foreach (self::KEYS as $needle) {
            if ($k === $needle || str_contains($k, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Literal secret values to hand to platform log functions that mask by value
     * (WHMCS logModuleCall's $replaceVars).
     *
     * @return list<string>
     */
    public static function secretValues(Credentials $credentials): array
    {
        return array_values(array_filter([$credentials->token, $credentials->refreshToken], static fn ($v): bool => $v !== null && $v !== ''));
    }
}
