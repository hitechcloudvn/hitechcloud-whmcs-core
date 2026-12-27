<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Whmcs;

use HiTechCloud\Reseller\ApiClient;
use HiTechCloud\Reseller\Credentials;
use HiTechCloud\Reseller\Environment;
use HiTechCloud\Reseller\Redactor;

/**
 * Builds the API client for a WHMCS call. Credentials come from, in order:
 *   1. the server assigned to the product (Setup → Servers: password = API token,
 *      hostname = api.hitechcloud.vn or ote.hitechcloud.vn) — WHMCS stores it encrypted;
 *   2. the addon settings (Addons → HiTechCloud Reseller).
 * Every call is written to the WHMCS module log (only when the admin enabled module logging)
 * with tokens masked.
 */
final class ClientFactory
{
    public const VERSION = '0.1.0';

    /** @var mixed Guzzle handler injected by tests */
    private static $handler = null;
    /** @var (callable(float): void)|null */
    private static $sleep = null;

    /** @param mixed $handler */
    public static function setTestHandler($handler, ?callable $sleep = null): void
    {
        self::$handler = $handler;
        self::$sleep = $sleep;
    }

    /** @return array<string, mixed> options for a raw SDK client (login flow) */
    public static function sdkOptions(): array
    {
        $options = ['userAgent' => 'hitechcloud-whmcs/' . self::VERSION];
        if (self::$handler !== null) {
            $options['handler'] = self::$handler;
        }
        if (self::$sleep !== null) {
            $options['sleep'] = self::$sleep;
        }

        return $options;
    }

    /** @param array<string, mixed> $params WHMCS module parameters */
    public static function fromParams(array $params, string $module = 'hitechcloud'): ApiClient
    {
        $token = trim((string) ($params['serverpassword'] ?? ''));
        if ($token !== '') {
            $host = (string) ($params['serverhostname'] ?? '');
            $env = $host !== '' ? Environment::fromString($host) : Settings::environment();

            return self::make(new Credentials($env, $token), $module, false);
        }

        return self::fromSettings($module);
    }

    public static function fromSettings(string $module = 'hitechcloud'): ApiClient
    {
        return self::make(Settings::credentials(), $module, true);
    }

    public static function fromCredentials(Credentials $credentials, string $module = 'hitechcloud'): ApiClient
    {
        return self::make($credentials, $module, false);
    }

    private static function make(Credentials $credentials, string $module, bool $persist): ApiClient
    {
        $secrets = Redactor::secretValues($credentials);
        $logger = static function (string $action, array $request, $response) use ($module, $secrets): void {
            if (function_exists('logModuleCall') && Settings::bool('log_calls')) {
                \logModuleCall($module, $action, $request, $response, '', $secrets);
            }
        };
        $onTokens = $persist ? static function (string $token, ?string $refresh): void {
            Settings::set('api_token', $token);
            if ($refresh !== null) {
                Settings::set('refresh_token', $refresh);
            }
        } : null;
        return new ApiClient($credentials, self::sdkOptions(), $logger, $onTokens);
    }
}
