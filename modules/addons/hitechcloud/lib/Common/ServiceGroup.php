<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * A family of upstream products sold through one module (cloud servers, dedicated servers,
 * storage …). Groups only describe what is specific to them; ordering, cancellation, renewal and
 * sync live in Lifecycle and the platform core.
 */
abstract class ServiceGroup
{
    /** e.g. "cloudserver" — also the module name suffix (hitechcloud_cloudserver). */
    abstract public function slug(): string;

    /** @return array{vi: string, en: string} */
    abstract public function title(): array;

    /** @return list<Action> */
    abstract public function actions(): array;

    /** Upstream catalogue categories that belong to this group, matched case-insensitively against the category name. */
    /** @return list<string> */
    public function categoryKeywords(): array
    {
        return [];
    }

    /** "product" = POST /order/{id}; "certificate" = POST /certificate/order. */
    public function orderKind(): string
    {
        return 'product';
    }

    /**
     * Data for the service page. The default is the upstream service record without secrets.
     *
     * @return array<string, mixed>
     */
    public function overview(ApiClient $api, int $serviceId, ServiceMethods $methods): array
    {
        $service = (new Lifecycle($api))->service($serviceId);
        unset($service['password'], $service['rootpassword']);

        return ['service' => $service];
    }

    /**
     * What to do upstream when the reseller suspends the service locally. The User API has no
     * suspend route for customer accounts; groups that can stop the resource (power off) do so
     * here when the product enables it. Returns a sentence describing what happened, or null
     * when nothing could be done upstream (the caller then records a local-only suspension).
     */
    public function suspendRemote(ApiClient $api, int $serviceId, ServiceMethods $methods): ?string
    {
        return null;
    }

    public function unsuspendRemote(ApiClient $api, int $serviceId, ServiceMethods $methods): ?string
    {
        return null;
    }

    /** @return list<Action> actions this service actually supports */
    public function availableActions(ServiceMethods $methods, bool $clientOnly = false): array
    {
        return array_values(array_filter(
            $this->actions(),
            static fn (Action $a): bool => (!$clientOnly || $a->client) && $a->availableOn($methods)
        ));
    }

    public function action(string $key): ?Action
    {
        foreach ($this->actions() as $a) {
            if ($a->key === $key) {
                return $a;
            }
        }

        return null;
    }

    /**
     * First VM of a multi-VM service (GET /service/{id}/vms), or the one the caller named.
     *
     * @param array<string, mixed> $input
     */
    protected static function vmId(ApiClient $api, int $serviceId, array $input = []): string
    {
        if (!empty($input['vmid']) && preg_match('/^[A-Za-z0-9._:-]{1,64}$/', (string) $input['vmid'])) {
            return (string) $input['vmid'];
        }
        $res = $api->get('/service/' . $serviceId . '/vms');
        $vms = $res['vms'] ?? $res;
        if (is_array($vms)) {
            foreach ($vms as $key => $vm) {
                if (is_array($vm) && isset($vm['id']) && is_scalar($vm['id'])) {
                    return (string) $vm['id'];
                }
                if (is_array($vm) && is_string($key)) {
                    return (string) $key;
                }
            }
        }
        throw new ApiError('no virtual machine found on upstream service #' . $serviceId, ApiError::KIND_BODY, 200, ['no_vm']);
    }

    /**
     * Shorthand for a handler that calls one route and reports success.
     *
     * @param array<string, mixed> $body
     */
    protected static function simple(string $method, string $path, array $body = [], string $message = 'success'): callable
    {
        return static function (ApiClient $api, int $serviceId) use ($method, $path, $body, $message): ActionResult {
            $api->call($method, str_replace('@id', (string) $serviceId, $path), $method === 'GET' ? null : $body);

            return ActionResult::ok($message);
        };
    }

    /** @return array{vi: string, en: string} */
    protected static function t(string $vi, string $en): array
    {
        return ['vi' => $vi, 'en' => $en];
    }
}
