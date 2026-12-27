<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * One button a service group offers. `requires` lists the upstream routes (as in
 * GET /service/{id}/methods) that must ALL be present for the button to be shown; one of
 * `anyOf` route sets may be used instead when the same verb exists on several platforms.
 */
final class Action
{
    public string $key;
    /** @var array{vi: string, en: string} */
    public array $label;
    public bool $client;
    public bool $confirm;
    /** @var list<list<string>> each entry is a set of "METHOD /route" that must all be present */
    public array $anyOf;
    /** @var list<array{name: string, label: array{vi: string, en: string}, type: string, required: bool}> */
    public array $inputs;
    /** @var callable(ApiClient, int, array<string, string>, ServiceMethods): ActionResult */
    private $handler;

    /**
     * @param array{vi: string, en: string} $label
     * @param list<list<string>> $anyOf
     * @param callable(ApiClient, int, array<string, string>, ServiceMethods): ActionResult $handler
     * @param list<array{name: string, label: array{vi: string, en: string}, type: string, required: bool}> $inputs
     */
    public function __construct(string $key, array $label, array $anyOf, callable $handler, bool $client = true, bool $confirm = false, array $inputs = [])
    {
        $this->key = $key;
        $this->label = $label;
        $this->anyOf = $anyOf;
        $this->handler = $handler;
        $this->client = $client;
        $this->confirm = $confirm;
        $this->inputs = $inputs;
    }

    public function label(string $lang = 'vi'): string
    {
        return str_starts_with(strtolower($lang), 'vi') ? $this->label['vi'] : $this->label['en'];
    }

    /** Available on this service? An action without route requirements is always available. */
    public function availableOn(ServiceMethods $methods): bool
    {
        if ($this->anyOf === []) {
            return true;
        }
        foreach ($this->anyOf as $set) {
            $ok = true;
            foreach ($set as $route) {
                [$verb, $path] = explode(' ', $route, 2);
                if (!$methods->has($verb, $path)) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $input */
    public function run(ApiClient $api, int $serviceId, array $input, ServiceMethods $methods): ActionResult
    {
        foreach ($this->inputs as $field) {
            if ($field['required'] && trim((string) ($input[$field['name']] ?? '')) === '') {
                return ActionResult::fail('missing field: ' . $field['name']);
            }
        }

        return ($this->handler)($api, $serviceId, $input, $methods);
    }

    /**
     * @param array{vi: string, en: string} $label
     * @return array{name: string, label: array{vi: string, en: string}, type: string, required: bool}
     */
    public static function input(string $name, array $label, string $type = 'text', bool $required = true): array
    {
        return ['name' => $name, 'label' => $label, 'type' => $type, 'required' => $required];
    }
}
