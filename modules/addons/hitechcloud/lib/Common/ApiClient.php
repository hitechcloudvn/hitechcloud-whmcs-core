<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

use HiTechCloud\SDK\AuthenticationException;
use HiTechCloud\SDK\HiTechCloud;
use HiTechCloud\SDK\HiTechCloudException;
use HiTechCloud\SDK\NetworkException;
use HiTechCloud\SDK\RateLimitException;
use HiTechCloud\SDK\TwoFactorRequiredException;

/**
 * Thin layer over the official PHP SDK (hitechcloud/sdk). The SDK owns transport, retries with
 * Retry-After, token refresh and the resource methods; this class adds what a billing platform
 * needs on top:
 *
 *  1. one exception type (ApiError) for HTTP errors, transport errors and the HTTP 200 responses
 *     whose body carries an `error` list — a module that trusted the status code alone would
 *     report failed orders as placed;
 *  2. a log hook that only ever sees redacted data;
 *  3. a hook to persist a refreshed JWT pair (PATs are never refreshed).
 */
class ApiClient
{
    public const VERSION = '0.1.1';

    private HiTechCloud $sdk;
    private Credentials $credentials;
    /** @var (callable(string, array<string, mixed>, mixed): void)|null */
    private $logger;
    /** @var (callable(string, ?string): void)|null */
    private $onTokens;

    /**
     * @param array{handler?: mixed, userAgent?: string, timeout?: float, maxRetries?: int, maxRetryDelay?: float, sleep?: callable(float): void} $options
     * @param (callable(string, array<string, mixed>, mixed): void)|null $logger action, redacted request, redacted response or error text
     * @param (callable(string, ?string): void)|null $onTokens called with the new token pair after an automatic refresh
     */
    public function __construct(Credentials $credentials, array $options = [], ?callable $logger = null, ?callable $onTokens = null)
    {
        $this->credentials = $credentials;
        $this->logger = $logger;
        $this->onTokens = $onTokens;
        $sdkOptions = [
            'userAgent' => $options['userAgent'] ?? ('hitechcloud-reseller/' . self::VERSION),
            'maxRetryDelay' => $options['maxRetryDelay'] ?? 20.0,
        ];
        if ($credentials->refreshToken !== null) {
            $sdkOptions['refreshToken'] = $credentials->refreshToken;
        }
        foreach (['handler', 'sleep'] as $key) {
            if (isset($options[$key])) {
                $sdkOptions[$key] = $options[$key];
            }
        }
        $this->sdk = new HiTechCloud(
            $credentials->environment->baseUrl(),
            null,
            null,
            $credentials->token ?? '',
            (float) ($options['timeout'] ?? 30),
            (int) ($options['maxRetries'] ?? 2),
            $sdkOptions
        );
    }

    public function environment(): Environment
    {
        return $this->credentials->environment;
    }

    public function credentials(): Credentials
    {
        return $this->credentials;
    }

    /** The SDK client, for resource methods (e.g. ->domains->getNameservers()). Wrap calls in run(). */
    public function sdk(): HiTechCloud
    {
        return $this->sdk;
    }

    /**
     * Any endpoint by path, e.g. call('POST', '/service/12/htcpve/power', ['action' => 'reboot']).
     *
     * @param array<string, mixed>|null $body
     * @param array<string, mixed> $query
     * @return array<mixed>
     */
    public function call(string $method, string $path, ?array $body = null, array $query = []): array
    {
        return $this->run(
            strtoupper($method) . ' ' . $path,
            fn (HiTechCloud $sdk): array => $sdk->request($method, $path, $body, $query),
            ['body' => $body, 'query' => $query]
        );
    }

    /**
     * @param array<string, mixed> $query
     * @return array<mixed>
     */
    public function get(string $path, array $query = []): array
    {
        return $this->call('GET', $path, null, $query);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<mixed>
     */
    public function post(string $path, array $body = []): array
    {
        return $this->call('POST', $path, $body);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<mixed>
     */
    public function put(string $path, array $body = []): array
    {
        return $this->call('PUT', $path, $body);
    }

    /** @return array<mixed> */
    public function delete(string $path): array
    {
        return $this->call('DELETE', $path);
    }

    /**
     * Run one SDK call with error normalisation, logging and token persistence.
     *
     * @template T
     * @param callable(HiTechCloud): T $fn
     * @param array<string, mixed> $request what to log as the request (redacted here)
     * @return T
     */
    public function run(string $action, callable $fn, array $request = [])
    {
        if (!$this->credentials->isConfigured()) {
            throw ApiError::config('no API token configured (create a personal access token hbuat_... in my.hitechcloud.vn → Account → API tokens)');
        }
        $before = $this->sdk->getToken();
        try {
            $result = $fn($this->sdk);
        } catch (HiTechCloudException $e) {
            $error = self::fromSdk($e);
            $this->log($action, $request, $error->summary());
            throw $error;
        } finally {
            $this->persistTokens($before);
        }
        if (is_array($result)) {
            $bodyError = self::bodyError($result);
            if ($bodyError !== null) {
                $this->log($action, $request, $result);
                throw new ApiError(implode('; ', $bodyError), ApiError::KIND_BODY, 200, $bodyError, null, $result);
            }
        }
        $this->log($action, $request, $result);

        return $result;
    }

    /**
     * The `error` list of a 200 response, or null when the body reports success.
     *
     * @param array<mixed> $body
     * @return list<string>|null
     */
    public static function bodyError(array $body): ?array
    {
        $errors = [];
        if (array_key_exists('error', $body)) {
            $errors = self::strings($body['error']);
        }
        if ($errors === [] && array_key_exists('success', $body) && $body['success'] === false) {
            $errors = self::strings($body['message'] ?? $body['info'] ?? 'request rejected');
            if ($errors === []) {
                $errors = ['request rejected'];
            }
        }

        return $errors === [] ? null : $errors;
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private static function strings($value): array
    {
        if (is_string($value)) {
            return trim($value) === '' ? [] : [trim($value)];
        }
        if (!is_array($value)) {
            return is_scalar($value) && $value !== false && $value !== true ? [(string) $value] : [];
        }
        $out = [];
        foreach ($value as $v) {
            foreach (self::strings($v) as $s) {
                $out[] = $s;
            }
        }

        return $out;
    }

    public static function fromSdk(HiTechCloudException $e): ApiError
    {
        $body = $e->getData();
        $errors = is_array($body) ? (self::bodyError($body) ?? []) : [];
        $message = $errors !== [] ? implode('; ', $errors) : $e->getMessage();
        if ($e instanceof TwoFactorRequiredException || in_array('mfa_required', $errors, true)) {
            return new ApiError('two-factor authentication required — use a personal access token (hbuat_...) for modules and cron', ApiError::KIND_MFA, 401, $errors, null, $body, $e);
        }
        if ($e instanceof AuthenticationException) {
            return new ApiError('authentication failed: ' . $message . ' — check the API token and the selected environment', ApiError::KIND_AUTH, $e->getStatusCode(), $errors, null, $body, $e);
        }
        if ($e instanceof RateLimitException) {
            $retry = $e->getRetryAfter();

            return new ApiError('rate limited: ' . $message, ApiError::KIND_RATE_LIMIT, 429, $errors, $retry !== null ? (float) $retry : null, $body, $e);
        }
        if ($e instanceof NetworkException) {
            return new ApiError('network error: ' . $e->getMessage(), ApiError::KIND_NETWORK, 0, $errors, null, null, $e);
        }

        return new ApiError($message, ApiError::KIND_HTTP, $e->getStatusCode(), $errors, null, $body, $e);
    }

    /**
     * @param array<string, mixed> $request
     * @param mixed $response
     */
    private function log(string $action, array $request, $response): void
    {
        if ($this->logger === null) {
            return;
        }
        try {
            ($this->logger)($action, Redactor::redact($request), Redactor::redact($response));
        } catch (\Throwable $ignored) {
            // A broken log sink must never turn a successful upstream call into a failure.
        }
    }

    private function persistTokens(?string $before): void
    {
        $after = $this->sdk->getToken();
        if ($after !== null && $after !== $before && $this->onTokens !== null) {
            ($this->onTokens)($after, $this->sdk->getRefreshToken());
        }
    }
}
