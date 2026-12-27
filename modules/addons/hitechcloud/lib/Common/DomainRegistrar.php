<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller;

/**
 * Platform-neutral domain operations on the User API (domain/*, contact, DNS of a domain).
 * Upstream domain IDs are looked up by name and cached per instance.
 */
class DomainRegistrar
{
    private ApiClient $api;
    /** @var array<string, int> */
    private array $ids = [];
    /** @var array<string, array{id: int, periods: array<int, array{register: float, transfer: float, renew: float, redemption: float}>}>|null */
    private ?array $tlds = null;

    /** @var array<string, array<string, mixed>> POST /domain/lookup answers by domain */
    private array $lookups = [];

    public function __construct(ApiClient $api)
    {
        $this->api = $api;
    }

    public static function normalize(string $domain): string
    {
        $d = strtolower(trim($domain, " .\t\n\r"));
        if (function_exists('idn_to_ascii') && preg_match('/[^\x20-\x7e]/', $d)) {
            $ascii = idn_to_ascii($d, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            if (is_string($ascii) && $ascii !== '') {
                $d = $ascii;
            }
        }

        return $d;
    }

    public static function tldOf(string $domain): string
    {
        $d = self::normalize($domain);
        $pos = strpos($d, '.');

        return $pos === false ? '' : substr($d, $pos);
    }

    /** True / false, or null when upstream did not answer clearly. */
    public function isAvailable(string $domain): ?bool
    {
        $name = self::normalize($domain);
        try {
            $res = $this->api->run('POST /domain/lookup', fn ($sdk) => $sdk->domains->checkAvailability($name), ['name' => $name]);
        } catch (ApiError $e) {
            if ($e->kind() === ApiError::KIND_BODY) {
                return false;
            }
            throw $e;
        }
        $this->lookups[$name] = $res;
        if (isset($res['available']) && is_bool($res['available'])) {
            return $res['available'];
        }
        $status = strtolower((string) ($res['status'] ?? ''));
        if ($status === 'ok' || $status === 'available') {
            return true;
        }
        if ($res === [] || $status !== '') {
            return false;
        }

        return null;
    }

    /** Upstream domain ID, or null when the reseller account has no domain of that name. */
    public function findId(string $domain): ?int
    {
        $name = self::normalize($domain);
        if (isset($this->ids[$name])) {
            return $this->ids[$name];
        }
        try {
            $res = $this->api->run('GET /domain/name/' . $name, fn ($sdk) => $sdk->domains->getByName($name));
        } catch (ApiError $e) {
            if ($e->status() === 404 || $e->kind() === ApiError::KIND_BODY) {
                return null;
            }
            throw $e;
        }
        $rows = $res['details'] ?? [];
        if (is_array($rows) && isset($rows['id'])) {
            $rows = [$rows];
        }
        $best = null;
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (!is_array($row) || !isset($row['id']) || strtolower((string) ($row['name'] ?? '')) !== $name) {
                continue;
            }
            // Prefer the live record when the account holds an old cancelled one of the same name.
            if ($best === null || strcasecmp((string) ($row['status'] ?? ''), 'Active') === 0) {
                $best = (int) $row['id'];
            }
        }
        if ($best !== null) {
            $this->ids[$name] = $best;
        }

        return $best;
    }

    public function requireId(string $domain): int
    {
        $id = $this->findId($domain);
        if ($id === null) {
            throw new ApiError('domain ' . self::normalize($domain) . ' is not in the HiTechCloud reseller account', ApiError::KIND_HTTP, 404, ['domain_not_found']);
        }

        return $id;
    }

    /** @return array<mixed> */
    public function details(int $id): array
    {
        $res = $this->api->run('GET /domain/' . $id, fn ($sdk) => $sdk->domains->get($id));

        return is_array($res['details'] ?? null) ? $res['details'] : [];
    }

    /**
     * TLD ID and prices from GET /domain/order. When that list is not served (some gateways,
     * e.g. the OTE sandbox, answer 404/501) or misses the TLD, the TLD ID and periods that
     * POST /domain/lookup returns for $domain are used instead.
     *
     * @return array{id: int, periods: array<int, array{register: float, transfer: float, renew: float, redemption: float}>}|null
     */
    public function tld(string $tld, ?string $domain = null): ?array
    {
        $key = '.' . ltrim(strtolower($tld), '.');
        if ($this->tlds === null) {
            try {
                $this->tlds = (new Catalog($this->api))->tlds();
            } catch (ApiError $e) {
                if ($domain === null || !in_array($e->status(), [404, 501], true)) {
                    throw $e;
                }
                $this->tlds = [];
            }
        }
        if (isset($this->tlds[$key]) || $domain === null) {
            return $this->tlds[$key] ?? null;
        }
        $name = self::normalize($domain);
        if (!isset($this->lookups[$name])) {
            $this->isAvailable($name);
        }
        $res = $this->lookups[$name] ?? [];
        $first = is_array($res['periods'] ?? null) ? reset($res['periods']) : null;
        if (!is_array($first) || (int) ($first['id'] ?? 0) <= 0 || self::tldOf($name) !== $key) {
            return null;
        }

        return $this->tlds[$key] = ['id' => (int) $first['id'], 'periods' => Catalog::tldPeriods($res['periods'])];
    }

    /**
     * @param list<string> $nameservers
     * @param array{registrant?: int, admin?: int, tech?: int, billing?: int} $contacts
     * @param array<string, mixed> $data extra TLD data (domain/order/{tld_id}/form)
     */
    public function register(string $domain, int $years, array $nameservers, array $contacts = [], array $data = [], ?int $payMethod = null): OrderResult
    {
        return $this->order('register', $domain, $years, $nameservers, $contacts, $data, null, $payMethod);
    }

    /**
     * @param list<string> $nameservers
     * @param array{registrant?: int, admin?: int, tech?: int, billing?: int} $contacts
     * @param array<string, mixed> $data
     */
    public function transfer(string $domain, int $years, string $epp, array $nameservers, array $contacts = [], array $data = [], ?int $payMethod = null): OrderResult
    {
        return $this->order('transfer', $domain, $years, $nameservers, $contacts, $data, $epp, $payMethod);
    }

    /**
     * @param list<string> $nameservers
     * @param array{registrant?: int, admin?: int, tech?: int, billing?: int} $contacts
     * @param array<string, mixed> $data
     */
    private function order(string $action, string $domain, int $years, array $nameservers, array $contacts, array $data, ?string $epp, ?int $payMethod): OrderResult
    {
        $name = self::normalize($domain);
        $tld = $this->tld(self::tldOf($name), $name);
        if ($tld === null || $tld['id'] <= 0) {
            throw ApiError::unsupported('TLD ' . self::tldOf($name) . ' is not offered to this reseller account');
        }
        $body = ['name' => $name, 'years' => max(1, min(10, $years)), 'action' => $action, 'tld_id' => $tld['id']];
        $ns = array_values(array_slice(array_filter(array_map('trim', $nameservers), static fn ($v): bool => $v !== ''), 0, 4));
        if (count($ns) >= 2) {
            $body['nameservers'] = $ns;
        }
        foreach (['registrant', 'admin', 'tech', 'billing'] as $role) {
            if (!empty($contacts[$role])) {
                $body[$role] = (int) $contacts[$role];
            }
        }
        if ($epp !== null && $epp !== '') {
            $body['epp'] = $epp;
        }
        if ($data !== []) {
            $body['data'] = $data;
        }
        if ($payMethod !== null && $payMethod > 0) {
            $body['pay_method'] = $payMethod;
        }
        $res = $this->api->run('POST /domain/order', fn ($sdk) => $sdk->domains->createOrder($body), $body);

        return OrderResult::fromResponse($res);
    }

    public function renew(int $id, int $years, ?int $payMethod = null): OrderResult
    {
        $body = ['years' => max(1, min(10, $years))];
        if ($payMethod !== null && $payMethod > 0) {
            $body['pay_method'] = $payMethod;
        }
        $res = $this->api->run('POST /domain/' . $id . '/renew', fn ($sdk) => $sdk->domains->renew($id, $body), $body);

        return OrderResult::fromResponse($res);
    }

    /** @return list<string> */
    public function nameservers(int $id): array
    {
        $res = $this->api->run('GET /domain/' . $id . '/ns', fn ($sdk) => $sdk->domains->getNameservers($id));
        $list = $res['nameservers'] ?? $res['ns'] ?? $res;
        $out = [];
        foreach (is_array($list) ? $list : [] as $k => $v) {
            if (is_string($v) && $v !== '' && (is_int($k) || preg_match('/^ns\d+$/', (string) $k))) {
                $out[] = strtolower($v);
            }
        }

        return $out;
    }

    /** @param list<string> $nameservers */
    public function setNameservers(int $id, array $nameservers): void
    {
        $ns = array_values(array_filter(array_map(static fn ($v): string => strtolower(trim((string) $v)), $nameservers), static fn ($v): bool => $v !== ''));
        if (count($ns) < 2) {
            throw ApiError::config('at least two nameservers are required');
        }
        $body = ['nameservers' => $ns];
        $this->api->run('PUT /domain/' . $id . '/ns', fn ($sdk) => $sdk->domains->setNameservers($id, $body), $body);
    }

    /** The EPP code, or null when upstream e-mailed it to the registrant instead of returning it. */
    public function eppCode(int $id): ?string
    {
        $res = $this->api->run('GET /domain/' . $id . '/epp', fn ($sdk) => $sdk->domains->getEppCode($id));
        foreach (['epp_code', 'epp', 'code', 'auth_code'] as $k) {
            if (isset($res[$k]) && is_scalar($res[$k]) && (string) $res[$k] !== '') {
                return (string) $res[$k];
            }
        }

        return null;
    }

    /**
     * Registrar lock state: true locked, false unlocked, null unknown.
     * The User API answers {"success": true, "registrar_lock": ...}; older/alternative shapes
     * (reglock, lock, locked, status) are still accepted.
     */
    public function isLocked(int $id): ?bool
    {
        $res = $this->api->run('GET /domain/' . $id . '/reglock', fn ($sdk) => $sdk->domains->getRegLock($id));

        return self::lockState(is_array($res) ? $res : []);
    }

    /** @param array<string, mixed> $res */
    public static function lockState(array $res): ?bool
    {
        foreach (['registrar_lock', 'registrarLock', 'reglock', 'lock', 'locked', 'status'] as $k) {
            if (!array_key_exists($k, $res)) {
                continue;
            }
            $v = $res[$k];
            if (is_array($v)) {
                $v = $v['value'] ?? $v['status'] ?? null;
            }
            if ($v === null || $v === '') {
                return null;
            }
            if (is_bool($v)) {
                return $v;
            }
            $s = strtolower(trim((string) (is_scalar($v) ? $v : '')));
            if (in_array($s, ['1', 'true', 'locked', 'lock', 'on', 'yes', 'enabled'], true)) {
                return true;
            }
            if (in_array($s, ['0', 'false', 'unlocked', 'unlock', 'off', 'no', 'disabled'], true)) {
                return false;
            }

            return null;
        }

        return null;
    }

    public function setLock(int $id, bool $locked): void
    {
        $body = ['switch' => $locked];
        $this->api->run('PUT /domain/' . $id . '/reglock', fn ($sdk) => $sdk->domains->setRegLock($id, $body), $body);
    }

    public function setIdProtection(int $id, bool $enabled): void
    {
        $body = ['switch' => $enabled];
        $this->api->run('PUT /domain/' . $id . '/idprotection', fn ($sdk) => $sdk->domains->toggleIdProtection($id, $body), $body);
    }

    public function refresh(int $id): void
    {
        $this->api->run('POST /domain/' . $id . '/sync', fn ($sdk) => $sdk->domains->sync($id));
    }

    /** @return list<array{index: int, name: string, type: string, content: string, priority: int, ttl: int}> */
    public function dnsRecords(int $id): array
    {
        $res = $this->api->run('GET /domain/' . $id . '/dns', fn ($sdk) => $sdk->dnsManage->getRecords($id));
        $out = [];
        foreach ((array) ($res['records'] ?? []) as $i => $r) {
            if (!is_array($r)) {
                continue;
            }
            $out[] = [
                'index' => (int) ($r['id'] ?? $i),
                'name' => (string) ($r['name'] ?? ''),
                'type' => strtoupper((string) ($r['type'] ?? '')),
                'content' => (string) ($r['content'] ?? ''),
                'priority' => (int) ($r['priority'] ?? 0),
                'ttl' => (int) ($r['ttl'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Make the domain's DNS equal to $wanted: delete records that are gone (highest index first,
     * so earlier indexes stay valid), add the new ones, keep the rest untouched.
     *
     * @param list<array{name: string, type: string, content: string, priority?: int}> $wanted
     * @return array{added: int, removed: int}
     */
    public function saveDns(int $id, array $wanted): array
    {
        $key = static fn (array $r): string => strtolower(trim((string) $r['name'])) . '|' . strtoupper((string) $r['type']) . '|' . trim((string) $r['content']) . '|' . (int) ($r['priority'] ?? 0);
        $current = $this->dnsRecords($id);
        $want = [];
        foreach ($wanted as $r) {
            if (trim((string) ($r['type'] ?? '')) === '' || trim((string) ($r['content'] ?? '')) === '') {
                continue;
            }
            $want[$key($r)] = $r;
        }
        $have = [];
        foreach ($current as $r) {
            $have[$key($r)] = $r;
        }
        $remove = array_diff_key($have, $want);
        usort($remove, static fn (array $a, array $b): int => $b['index'] <=> $a['index']);
        foreach ($remove as $r) {
            $index = $r['index'];
            $this->api->run('DELETE /domain/' . $id . '/dns/' . $index, fn ($sdk) => $sdk->dnsManage->deleteRecord($id, $index));
        }
        $added = 0;
        foreach (array_diff_key($want, $have) as $r) {
            $body = ['name' => trim((string) $r['name']), 'type' => strtoupper((string) $r['type']), 'content' => trim((string) $r['content'])];
            if (!empty($r['priority'])) {
                $body['priority'] = (int) $r['priority'];
            }
            $this->api->run('POST /domain/' . $id . '/dns', fn ($sdk) => $sdk->dnsManage->createRecord($id, $body), $body);
            $added++;
        }

        return ['added' => $added, 'removed' => count($remove)];
    }

    /**
     * Create an upstream contact for a registrant. Keys follow the User API contact form
     * (firstname, lastname, companyname, email, address1, city, state, postcode, country,
     * phonenumber, and for .vn: nationalid, birthday, gender, taxid). No password is set, so the
     * contact cannot log in and no welcome e-mail is triggered.
     *
     * @param array<string, string> $contact
     */
    public function createContact(array $contact): int
    {
        $allowed = ['type', 'firstname', 'lastname', 'companyname', 'email', 'address1', 'address2', 'city', 'state', 'postcode', 'country', 'phonenumber', 'nationalid', 'birthday', 'gender', 'taxid'];
        $body = array_filter(array_intersect_key($contact, array_flip($allowed)), static fn ($v): bool => $v !== '');
        $res = $this->api->run('POST /contact', fn ($sdk) => $sdk->contacts->create($body), $body);
        $id = $res['contact_id'] ?? $res['id'] ?? null;
        if (!is_numeric($id)) {
            throw new ApiError('contact was not created (no contact_id in response)', ApiError::KIND_BODY, 200, ['no_contact_id'], null, $res);
        }

        return (int) $id;
    }
}
