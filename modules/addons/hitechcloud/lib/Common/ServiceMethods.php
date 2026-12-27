<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * What one upstream service can do, from GET /service/{id}/methods. Capabilities are per
 * service, not per product type: two "Cloud Server" products can sit on different platforms
 * with different verbs. Buttons are only offered when the route is listed here.
 */
final class ServiceMethods
{
    /** @var array<string, true> "METHOD /route/with/@id" */
    private array $routes = [];

    /** @param list<array{method?: mixed, route?: mixed}> $methods */
    public function __construct(array $methods)
    {
        foreach ($methods as $m) {
            if (!is_array($m) || !isset($m['method'], $m['route'])) {
                continue;
            }
            $route = '/' . ltrim(str_replace('\\/', '/', (string) $m['route']), '/');
            $this->routes[strtoupper((string) $m['method']) . ' ' . $route] = true;
        }
    }

    public static function fetch(ApiClient $api, int $serviceId): self
    {
        $res = $api->run('GET /service/' . $serviceId . '/methods', fn ($sdk) => $sdk->services->getMethods($serviceId));
        $list = isset($res['methods']) && is_array($res['methods']) ? array_values($res['methods']) : [];

        return new self($list);
    }

    /** e.g. has('POST', '/service/@id/vms/@vmid/reboot') */
    public function has(string $method, string $route): bool
    {
        return isset($this->routes[strtoupper($method) . ' /' . ltrim($route, '/')]);
    }

    /** True if any listed route starts with the prefix, e.g. '/service/@id/s3'. */
    public function hasPrefix(string $prefix): bool
    {
        $prefix = '/' . ltrim($prefix, '/');
        foreach (array_keys($this->routes) as $key) {
            $route = substr($key, (int) strpos($key, ' ') + 1);
            if (str_starts_with($route, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public function all(): array
    {
        return array_keys($this->routes);
    }

    public function isEmpty(): bool
    {
        return $this->routes === [];
    }
}
