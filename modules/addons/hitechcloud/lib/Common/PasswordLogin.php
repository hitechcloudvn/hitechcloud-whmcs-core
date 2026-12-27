<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

use HiTechCloud\SDK\HiTechCloud;
use HiTechCloud\SDK\HiTechCloudException;
use HiTechCloud\SDK\TwoFactorRequiredException;

/**
 * Interactive alternative to a personal access token: e-mail + password, then the second factor
 * when the account has one (401 mfa_required → POST /login/mfa/send → POST /login/mfa). The
 * caller stores the resulting JWT pair (encrypted); the password is never stored.
 */
final class PasswordLogin
{
    private Environment $env;
    /** @var array<string, mixed> */
    private array $sdkOptions;

    /** @param array<string, mixed> $sdkOptions handler / userAgent for the SDK */
    public function __construct(Environment $env, array $sdkOptions = [])
    {
        $this->env = $env;
        $this->sdkOptions = $sdkOptions;
    }

    /**
     * @return array{done: bool, token?: string, refresh?: string, mfa_token?: string, methods?: list<string>}
     */
    public function start(string $email, string $password): array
    {
        try {
            $res = $this->sdk()->login($email, $password);
        } catch (TwoFactorRequiredException $e) {
            $body = is_array($e->getData()) ? $e->getData() : [];
            $token = (string) ($body['mfa_token'] ?? '');
            if ($token === '') {
                throw new ApiError('second factor required but no mfa_token returned', ApiError::KIND_MFA, 401, ['mfa_required'], null, null, $e);
            }

            return ['done' => false, 'mfa_token' => $token, 'methods' => array_values(array_map('strval', (array) ($body['methods'] ?? [])))];
        } catch (HiTechCloudException $e) {
            throw ApiClient::fromSdk($e);
        }

        return self::pair($res);
    }

    /** Ask upstream to send the code by e-mail/Telegram (authenticator apps need no send). */
    public function sendCode(string $mfaToken, string $method = ''): void
    {
        try {
            $this->sdk()->request('POST', '/login/mfa/send', array_filter(['mfa_token' => $mfaToken, 'method' => $method]));
        } catch (HiTechCloudException $e) {
            throw ApiClient::fromSdk($e);
        }
    }

    /** @return array{done: bool, token?: string, refresh?: string} */
    public function finish(string $mfaToken, string $code): array
    {
        try {
            $res = $this->sdk()->request('POST', '/login/mfa', ['mfa_token' => $mfaToken, 'code' => trim($code)]);
        } catch (HiTechCloudException $e) {
            throw ApiClient::fromSdk($e);
        }
        $errors = ApiClient::bodyError($res);
        if ($errors !== null) {
            throw new ApiError('second factor rejected', ApiError::KIND_AUTH, 401, $errors);
        }

        return self::pair($res);
    }

    /**
     * @param array<mixed> $res
     * @return array{done: bool, token: string, refresh: string}
     */
    private static function pair(array $res): array
    {
        $token = (string) ($res['token'] ?? '');
        if ($token === '') {
            throw new ApiError('login returned no token', ApiError::KIND_AUTH, 401, ['no_token']);
        }

        return ['done' => true, 'token' => $token, 'refresh' => (string) ($res['refresh'] ?? $res['refresh_token'] ?? '')];
    }

    private function sdk(): HiTechCloud
    {
        // '' (not null): no Authorization header, and no fallback to HITECHCLOUD_TOKEN from the environment.
        return new HiTechCloud($this->env->baseUrl(), null, null, '', 30, 1, $this->sdkOptions);
    }
}
