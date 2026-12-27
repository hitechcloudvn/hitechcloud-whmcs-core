<?php

/**
 * Minimal stand-ins for the WHMCS functions and classes this code calls, for unit tests and
 * PHPStan. They record calls in $GLOBALS['whmcs_calls'] so tests can assert on them.
 * Never loaded inside WHMCS.
 */

namespace {
    if (!function_exists('encrypt')) {
        function encrypt(string $value): string
        {
            return 'enc:' . base64_encode(strrev($value));
        }
    }
    if (!function_exists('decrypt')) {
        function decrypt(string $value): string
        {
            return str_starts_with($value, 'enc:') ? strrev((string) base64_decode(substr($value, 4))) : '';
        }
    }
    if (!function_exists('logModuleCall')) {
        /**
         * @param mixed $request
         * @param mixed $response
         * @param mixed $processed
         * @param array<int, string> $replace
         */
        function logModuleCall(string $module, string $action, $request, $response, $processed = '', array $replace = []): void
        {
            $GLOBALS['whmcs_calls']['logModuleCall'][] = compact('module', 'action', 'request', 'response', 'replace');
        }
    }
    if (!function_exists('logActivity')) {
        function logActivity(string $message, int $userId = 0): void
        {
            $GLOBALS['whmcs_calls']['logActivity'][] = $message;
        }
    }
    if (!function_exists('localAPI')) {
        /**
         * @param array<string, mixed> $values
         * @return array<string, mixed>
         */
        function localAPI(string $command, array $values = [], string $adminUser = ''): array
        {
            $GLOBALS['whmcs_calls']['localAPI'][] = [$command, $values];
            $handler = $GLOBALS['whmcs_localapi'][$command] ?? null;

            return is_callable($handler) ? $handler($values) : ['result' => 'success'];
        }
    }
    if (!function_exists('check_token')) {
        function check_token(string $scope = 'WHMCS.default'): void
        {
        }
    }
    if (!function_exists('generate_token')) {
        function generate_token(string $type = 'form'): string
        {
            return $type === 'plain' ? 'test-token' : '<input type="hidden" name="token" value="test-token">';
        }
    }
    if (!function_exists('add_hook')) {
        function add_hook(string $hook, int $priority, callable $fn): void
        {
            $GLOBALS['whmcs_calls']['add_hook'][$hook][] = $fn;
        }
    }
}

namespace WHMCS\Database {
    if (!class_exists(Capsule::class)) {
        class Capsule
        {
            public static function connection(): object
            {
                throw new \RuntimeException('Capsule is not available outside WHMCS');
            }
        }
    }
}

namespace WHMCS\Domains\DomainLookup {
    if (!class_exists(SearchResult::class)) {
        class SearchResult
        {
            public const STATUS_REGISTERED = 'registered';
            public const STATUS_NOT_REGISTERED = 'available for registration';
            public const STATUS_UNKNOWN = 'unknown';
            public string $sld;
            public string $tld;
            public string $status = '';

            public function __construct(string $sld, string $tld)
            {
                $this->sld = $sld;
                $this->tld = $tld;
            }

            public function setStatus(string $status): void
            {
                $this->status = $status;
            }
        }
    }
    if (!class_exists(ResultsList::class)) {
        /** @extends \ArrayObject<int, SearchResult> */
        class ResultsList extends \ArrayObject
        {
        }
    }
}

namespace WHMCS\Results {
    if (!class_exists(ResultsList::class)) {
        /** @extends \ArrayObject<int, mixed> */
        class ResultsList extends \ArrayObject
        {
        }
    }
}

namespace WHMCS\Domain\TopLevel {
    if (!class_exists(ImportItem::class)) {
        class ImportItem
        {
            /** @var array<string, mixed> */
            public array $data = [];

            public function setExtension(string $v): self
            {
                $this->data['extension'] = $v;

                return $this;
            }

            public function setMinYears(int $v): self
            {
                $this->data['minYears'] = $v;

                return $this;
            }

            public function setMaxYears(int $v): self
            {
                $this->data['maxYears'] = $v;

                return $this;
            }

            public function setRegisterPrice(float $v): self
            {
                $this->data['registerPrice'] = $v;

                return $this;
            }

            public function setRenewPrice(float $v): self
            {
                $this->data['renewPrice'] = $v;

                return $this;
            }

            public function setTransferPrice(float $v): self
            {
                $this->data['transferPrice'] = $v;

                return $this;
            }

            public function setRedemptionFeePrice(float $v): self
            {
                $this->data['redemptionFeePrice'] = $v;

                return $this;
            }

            public function setCurrency(string $v): self
            {
                $this->data['currency'] = $v;

                return $this;
            }

            public function setEppRequired(bool $v): self
            {
                $this->data['eppRequired'] = $v;

                return $this;
            }
        }
    }
}
