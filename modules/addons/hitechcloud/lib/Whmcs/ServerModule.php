<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Whmcs;

use HiTechCloud\Reseller\ApiClient;
use HiTechCloud\Reseller\ApiError;
use HiTechCloud\Reseller\BillingCycle;
use HiTechCloud\Reseller\Catalog;
use HiTechCloud\Reseller\Lifecycle;
use HiTechCloud\Reseller\OrderResult;
use HiTechCloud\Reseller\Redactor;
use HiTechCloud\Reseller\ServiceGroup;
use HiTechCloud\Reseller\ServiceMethods;
use HiTechCloud\Reseller\StatusMap;

/**
 * Shared implementation behind every hitechcloud_<group> WHMCS provisioning module. The module
 * file is a list of WHMCS entry points that forward here with their ServiceGroup.
 *
 * configoption1  upstream product ID
 * configoption2  billing cycle sent upstream (auto = the WHMCS service's cycle)
 * configoption3  on suspend: "local" | "poweroff"
 * configoption4  on terminate: "end" (end of upstream period) | "immediate"
 * configoption5  auto-pay upstream invoices from the reseller credit (on/off)
 * configoption6  configurable option map, one "WHMCS option name = upstream custom field ID" per line
 * configoption7  let clients run service actions from the client area (on/off)
 */
class ServerModule
{
    private ServiceGroup $group;
    private string $module;

    public function __construct(ServiceGroup $group)
    {
        $this->group = $group;
        $this->module = 'hitechcloud_' . $group->slug();
    }

    public function group(): ServiceGroup
    {
        return $this->group;
    }

    /** @return array<string, mixed> */
    public function metaData(): array
    {
        return [
            'DisplayName' => 'HiTechCloud ' . $this->group->title()['en'],
            'APIVersion' => '1.1',
            'RequiresServer' => false,
            'DefaultNonSSLPort' => '443',
            'DefaultSSLPort' => '443',
            'ServiceSingleSignOnLabel' => 'Open console',
        ];
    }

    /** @return array<string, array<string, mixed>> */
    public function configOptions(): array
    {
        return [
            'Upstream product ID' => [
                'Type' => 'text', 'Size' => '10',
                'Description' => 'HiTechCloud product ID (Addons → HiTechCloud Reseller → Import fills it in)',
                'Loader' => $this->module . '_ProductLoader', 'SimpleMode' => true,
            ],
            'Billing cycle' => [
                'Type' => 'dropdown', 'Options' => 'auto,m,q,s,a,b,t', 'Default' => 'auto',
                'Description' => 'auto = same as the WHMCS service; or a fixed upstream cycle', 'SimpleMode' => true,
            ],
            'On suspend' => [
                'Type' => 'dropdown', 'Options' => 'local,poweroff', 'Default' => 'local',
                'Description' => 'local = suspend in WHMCS only (upstream keeps running and billing); poweroff = also stop the server upstream when the service supports it',
            ],
            'On terminate' => [
                'Type' => 'dropdown', 'Options' => 'end,immediate', 'Default' => 'end',
                'Description' => 'Upstream cancellation request: at the end of the upstream billing period, or immediately',
            ],
            'Auto-pay upstream' => [
                'Type' => 'yesno', 'Default' => 'on',
                'Description' => 'Pay the upstream order/renewal invoice from your HiTechCloud account credit',
            ],
            'Option map' => [
                'Type' => 'textarea', 'Rows' => '3', 'Cols' => '50',
                'Description' => 'Optional. One per line: WHMCS configurable option name = upstream custom field ID',
            ],
            'Client actions' => [
                'Type' => 'yesno', 'Default' => 'on',
                'Description' => 'Let clients use the service actions (power, rebuild …) in the client area',
            ],
        ];
    }

    /**
     * Loader for the product ID dropdown: upstream products whose category matches this group.
     *
     * @param array<string, mixed> $params
     * @return array<int|string, string>
     */
    public function productLoader(array $params): array
    {
        $api = ClientFactory::fromParams($params, $this->module);
        $keywords = $this->group->categoryKeywords();
        $catalog = new Catalog($api);
        $out = [];
        foreach ($catalog->categories() as $c) {
            if ($keywords !== [] && !self::matches($c['name'], $keywords)) {
                continue;
            }
            foreach ($catalog->products($c['id'], $c['name']) as $p) {
                $out[(string) $p['id']] = $c['name'] . ' — ' . $p['name'];
            }
        }
        if ($out === []) {
            throw new \RuntimeException('No matching upstream products. Check the API token and environment.');
        }

        return $out;
    }

    /** @param list<string> $keywords */
    public static function matches(string $name, array $keywords): bool
    {
        $n = mb_strtolower($name);
        foreach ($keywords as $k) {
            if (str_contains($n, mb_strtolower($k))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{success: bool, error?: string}
     */
    public function testConnection(array $params): array
    {
        try {
            $api = ClientFactory::fromParams($params, $this->module);
            $details = $api->run('GET /details', fn ($sdk) => $sdk->users->getDetails());
            if (!is_array($details['client'] ?? null)) {
                return ['success' => false, 'error' => 'Unexpected response from GET /details'];
            }

            return ['success' => true, 'error' => ''];
        } catch (ApiError $e) {
            return ['success' => false, 'error' => $e->summary()];
        }
    }

    /** @param array<string, mixed> $params */
    public function create(array $params): string
    {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        try {
            $api = ClientFactory::fromParams($params, $this->module);
            $env = $api->environment()->name();
            $link = Links::find(Links::SERVICE, $serviceId, $env);
            if ($link !== null && !empty($link['remote_id'])) {
                // Create pressed again: never place a second order; finish paying the first.
                return $this->settlePayment($api, $params, $link);
            }
            $result = $this->placeOrder($api, $params);
            if ($result->itemId === null && $result->orderNumber === null) {
                return 'HiTechCloud API: the order response named no order or service — check the upstream account before retrying';
            }
            Links::save(Links::SERVICE, $serviceId, $env, [
                'remote_id' => $result->itemId,
                'product_id' => (int) ($params['configoption1'] ?? 0),
                'order_num' => $result->orderNumber,
                'invoice_id' => $result->invoiceId,
                'paid' => 0,
                'remote_status' => StatusMap::PENDING,
            ]);
            Links::appendNote(Links::SERVICE, $serviceId, $env, sprintf('order #%s placed, upstream service #%s, invoice #%s', $result->orderNumber ?? '?', $result->itemId ?? '?', $result->invoiceId ?? '-'));
            $link = Links::find(Links::SERVICE, $serviceId, $env) ?? [];

            return $this->settlePayment($api, $params, $link);
        } catch (ApiError $e) {
            return $e->summary();
        }
    }

    /** @param array<string, mixed> $params */
    protected function placeOrder(ApiClient $api, array $params): OrderResult
    {
        $productId = (int) ($params['configoption1'] ?? 0);
        $cycle = $this->cycle($params);
        $domain = trim((string) ($params['domain'] ?? ''));
        if ($this->group->orderKind() === 'certificate') {
            return $this->orderCertificate($api, $params, $productId, $domain);
        }

        return (new Lifecycle($api))->orderProduct($productId, $cycle, $domain !== '' ? $domain : null, $this->customOptions($params));
    }

    /**
     * SSL: POST /certificate/order. CSR, approver e-mail and server software come from product
     * custom fields named "CSR", "Approver Email" and "Server Software".
     *
     * @param array<string, mixed> $params
     */
    protected function orderCertificate(ApiClient $api, array $params, int $productId, string $domain): OrderResult
    {
        $fields = array_change_key_case((array) ($params['customfields'] ?? []), CASE_LOWER);
        $csr = trim((string) ($fields['csr'] ?? ''));
        if ($csr === '' || !str_contains($csr, 'CERTIFICATE REQUEST')) {
            throw ApiError::config('custom field "CSR" is empty or not a PEM certificate request');
        }
        $months = BillingCycle::months($this->cycle($params));
        $body = [
            'product_id' => $productId,
            'csr' => $csr,
            'years' => max(1, intdiv(max(12, $months), 12)),
        ];
        if (!empty($fields['approver email'])) {
            $body['approver_email'] = trim((string) $fields['approver email']);
        }
        if (isset($fields['server software']) && $fields['server software'] !== '') {
            $body['software'] = (string) $fields['server software'];
        }
        if ($domain !== '') {
            $body['domain'] = $domain;
        }
        $res = $api->run('POST /certificate/order', fn ($sdk) => $sdk->ssl->createOrder($body), $body);

        return OrderResult::fromResponse($res);
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $link
     */
    private function settlePayment(ApiClient $api, array $params, array $link): string
    {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $env = $api->environment()->name();
        $invoice = (int) ($link['invoice_id'] ?? 0);
        if (!empty($link['paid']) || $invoice <= 0) {
            return 'success';
        }
        if (!self::on($params['configoption5'] ?? 'on')) {
            Links::appendNote(Links::SERVICE, $serviceId, $env, 'upstream invoice #' . $invoice . ' left for manual payment');

            return 'success';
        }
        $reason = (new Lifecycle($api))->payFromCredit($invoice);
        if ($reason === null) {
            Links::save(Links::SERVICE, $serviceId, $env, ['paid' => 1]);
            Links::appendNote(Links::SERVICE, $serviceId, $env, 'upstream invoice #' . $invoice . ' paid from credit');

            return 'success';
        }
        Links::appendNote(Links::SERVICE, $serviceId, $env, 'upstream invoice #' . $invoice . ' NOT paid: ' . $reason);

        return sprintf('HiTechCloud: order placed (upstream service #%s) but upstream invoice #%d is not paid: %s. Add funds to your HiTechCloud account, then run Create again — it will only retry the payment.', (string) ($link['remote_id'] ?? '?'), $invoice, $reason);
    }

    /** @param array<string, mixed> $params */
    public function suspend(array $params): string
    {
        return $this->withLink($params, function (ApiClient $api, int $remoteId, int $serviceId, string $env) use ($params): string {
            $what = 'suspended locally only — upstream service keeps running and is still billed';
            if (($params['configoption3'] ?? 'local') === 'poweroff') {
                $done = $this->group->suspendRemote($api, $remoteId, ServiceMethods::fetch($api, $remoteId));
                $what = $done !== null ? 'suspended; ' . $done : $what . ' (this service has no upstream power-off)';
            }
            Links::appendNote(Links::SERVICE, $serviceId, $env, $what);
            self::activity('Service #' . $serviceId . ' ' . $what . ' (HiTechCloud #' . $remoteId . ')', $params);

            return 'success';
        });
    }

    /** @param array<string, mixed> $params */
    public function unsuspend(array $params): string
    {
        return $this->withLink($params, function (ApiClient $api, int $remoteId, int $serviceId, string $env) use ($params): string {
            $what = 'unsuspended locally';
            if (($params['configoption3'] ?? 'local') === 'poweroff') {
                $done = $this->group->unsuspendRemote($api, $remoteId, ServiceMethods::fetch($api, $remoteId));
                $what = $done !== null ? 'unsuspended; ' . $done : $what;
            }
            Links::appendNote(Links::SERVICE, $serviceId, $env, $what);
            self::activity('Service #' . $serviceId . ' ' . $what . ' (HiTechCloud #' . $remoteId . ')', $params);

            return 'success';
        });
    }

    /** @param array<string, mixed> $params */
    public function terminate(array $params): string
    {
        return $this->withLink($params, function (ApiClient $api, int $remoteId, int $serviceId, string $env) use ($params): string {
            $life = new Lifecycle($api);
            $snap = $life->snapshot($remoteId);
            if (StatusMap::isFinal($snap['status'])) {
                Links::save(Links::SERVICE, $serviceId, $env, ['remote_status' => $snap['status']]);

                return 'success';
            }
            $immediate = ($params['configoption4'] ?? 'end') === 'immediate';
            $life->cancel($remoteId, $immediate, 'Terminated by reseller (WHMCS service #' . $serviceId . ')');
            $note = 'cancellation requested upstream (' . ($immediate ? 'immediate' : 'end of upstream billing period') . ')';
            Links::appendNote(Links::SERVICE, $serviceId, $env, $note);
            self::activity('Service #' . $serviceId . ': ' . $note . ' for HiTechCloud #' . $remoteId, $params);

            return 'success';
        });
    }

    /** @param array<string, mixed> $params */
    public function renew(array $params): string
    {
        return $this->withLink($params, function (ApiClient $api, int $remoteId, int $serviceId, string $env) use ($params): string {
            $life = new Lifecycle($api);
            $invoice = $life->renew($remoteId);
            if ($invoice === null) {
                Links::appendNote(Links::SERVICE, $serviceId, $env, 'renewal requested; upstream returned no invoice (already renewed or auto-renew)');

                return 'success';
            }
            Links::save(Links::SERVICE, $serviceId, $env, ['invoice_id' => $invoice, 'paid' => 0]);
            if (!self::on($params['configoption5'] ?? 'on')) {
                Links::appendNote(Links::SERVICE, $serviceId, $env, 'renewal invoice #' . $invoice . ' left for manual payment');

                return 'success';
            }
            $reason = $life->payFromCredit($invoice);
            if ($reason !== null) {
                Links::appendNote(Links::SERVICE, $serviceId, $env, 'renewal invoice #' . $invoice . ' NOT paid: ' . $reason);

                return 'HiTechCloud: renewal invoice #' . $invoice . ' is not paid: ' . $reason;
            }
            Links::save(Links::SERVICE, $serviceId, $env, ['paid' => 1]);
            Links::appendNote(Links::SERVICE, $serviceId, $env, 'renewal invoice #' . $invoice . ' paid from credit');

            return 'success';
        });
    }

    /** @param array<string, mixed> $params */
    public function changePackage(array $params): string
    {
        return $this->withLink($params, function (ApiClient $api, int $remoteId, int $serviceId, string $env) use ($params): string {
            $target = (int) ($params['configoption1'] ?? 0);
            $link = Links::find(Links::SERVICE, $serviceId, $env) ?? [];
            if ($target <= 0) {
                return 'HiTechCloud: the new product has no upstream product ID';
            }
            if ((int) ($link['product_id'] ?? 0) === $target) {
                return 'HiTechCloud: the new product maps to the same upstream product #' . $target . '; changing configurable options of a running service is not available through the User API — change it in my.hitechcloud.vn';
            }
            (new Lifecycle($api))->changeProduct($remoteId, $target, $this->cycle($params));
            Links::save(Links::SERVICE, $serviceId, $env, ['product_id' => $target]);
            Links::appendNote(Links::SERVICE, $serviceId, $env, 'package change to upstream product #' . $target . ' requested');

            return 'success';
        });
    }

    /**
     * Refresh the link from upstream (status, next due) — admin button and cron.
     *
     * @param array<string, mixed> $params
     */
    public function syncNow(array $params): string
    {
        return $this->withLink($params, function (ApiClient $api, int $remoteId, int $serviceId, string $env): string {
            $snap = (new Lifecycle($api))->snapshot($remoteId);
            Links::save(Links::SERVICE, $serviceId, $env, [
                'remote_status' => $snap['status'] ?? $snap['upstream_status'],
                'remote_next_due' => $snap['next_due'],
                'last_sync' => Db::now(),
            ]);

            return 'success';
        });
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    public function adminServicesTabFields(array $params): array
    {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        try {
            $env = ClientFactory::fromParams($params, $this->module)->environment();
        } catch (\Throwable $e) {
            return ['HiTechCloud' => htmlspecialchars($e->getMessage(), ENT_QUOTES)];
        }
        $link = Links::find(Links::SERVICE, $serviceId, $env->name()) ?? [];
        $e = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES);

        return [
            'HiTechCloud environment' => $e($env->label()),
            'HiTechCloud service ID' => '<input type="text" name="hitechcloud_remote_id" size="12" value="' . $e($link['remote_id'] ?? '') . '"> <small>Link an existing upstream service by entering its ID</small>',
            'Upstream status / next due' => $e(($link['remote_status'] ?? '-') . ' / ' . ($link['remote_next_due'] ?? '-')) . ' <small>(last sync ' . $e($link['last_sync'] ?? 'never') . ')</small>',
            'Upstream order / invoice' => $e('#' . ($link['order_num'] ?? '-') . ' / #' . ($link['invoice_id'] ?? '-') . (!empty($link['paid']) ? ' (paid)' : (!empty($link['invoice_id']) ? ' (unpaid)' : ''))),
            'HiTechCloud notes' => '<pre style="white-space:pre-wrap;max-height:160px;overflow:auto;margin:0">' . $e($link['note'] ?? '') . '</pre>',
        ];
    }

    /** @param array<string, mixed> $params */
    public function adminServicesTabFieldsSave(array $params): void
    {
        $raw = trim((string) ($_POST['hitechcloud_remote_id'] ?? ''));
        if ($raw === '' || !ctype_digit($raw)) {
            return;
        }
        $env = ClientFactory::fromParams($params, $this->module)->environment()->name();
        $serviceId = (int) ($params['serviceid'] ?? 0);
        $link = Links::find(Links::SERVICE, $serviceId, $env);
        if ($link === null || (string) ($link['remote_id'] ?? '') !== $raw) {
            Links::save(Links::SERVICE, $serviceId, $env, ['remote_id' => (int) $raw, 'product_id' => (int) ($params['configoption1'] ?? 0)]);
            Links::appendNote(Links::SERVICE, $serviceId, $env, 'linked manually to upstream service #' . $raw);
        }
    }

    /**
     * Admin buttons: every action of the group that needs no input, plus "Sync now".
     *
     * @return array<string, string>
     */
    public function adminButtons(): array
    {
        $out = ['Sync from HiTechCloud' => 'syncnow'];
        foreach ($this->group->actions() as $a) {
            if ($a->inputs === []) {
                $out[$a->label('en')] = 'action_' . $a->key;
            }
        }

        return $out;
    }

    /**
     * Run a group action from an admin button or the client area.
     *
     * @param array<string, mixed> $params
     * @param array<string, string> $input
     */
    public function runAction(array $params, string $key, array $input = []): \HiTechCloud\Reseller\ActionResult
    {
        $action = $this->group->action($key);
        if ($action === null) {
            return \HiTechCloud\Reseller\ActionResult::fail('unknown action');
        }
        $serviceId = (int) ($params['serviceid'] ?? 0);
        try {
            $api = ClientFactory::fromParams($params, $this->module);
            $link = Links::find(Links::SERVICE, $serviceId, $api->environment()->name());
            $remoteId = (int) ($link['remote_id'] ?? 0);
            if ($remoteId <= 0) {
                return \HiTechCloud\Reseller\ActionResult::fail('this service is not linked to a HiTechCloud service yet');
            }
            $methods = ServiceMethods::fetch($api, $remoteId);
            if (!$action->availableOn($methods)) {
                return \HiTechCloud\Reseller\ActionResult::fail('this service does not support "' . $action->label('en') . '"');
            }
            $result = $action->run($api, $remoteId, $input, $methods);
            self::activity('HiTechCloud action ' . $key . ' on service #' . $serviceId . ': ' . ($result->ok ? 'ok' : $result->message), $params);

            return $result;
        } catch (ApiError $e) {
            return \HiTechCloud\Reseller\ActionResult::fail($e->summary());
        }
    }

    /**
     * Client area. POSTed actions are checked against the WHMCS CSRF token and the service status.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function clientArea(array $params): array
    {
        $vars = ['hc_error' => '', 'hc_result' => null, 'hc_actions' => [], 'hc_overview' => [], 'hc_sections' => [], 'hc_group' => $this->group->slug(), 'hc_lang' => self::lang()];
        $serviceId = (int) ($params['serviceid'] ?? 0);
        try {
            $api = ClientFactory::fromParams($params, $this->module);
            $link = Links::find(Links::SERVICE, $serviceId, $api->environment()->name());
            $remoteId = (int) ($link['remote_id'] ?? 0);
            if ($remoteId <= 0) {
                $vars['hc_error'] = self::lang() === 'vi' ? 'Dịch vụ đang được khởi tạo.' : 'This service is being provisioned.';

                return ['templatefile' => 'templates/clientarea', 'vars' => $vars];
            }
            $methods = ServiceMethods::fetch($api, $remoteId);
            $allowed = self::on($params['configoption7'] ?? 'on') && ($params['status'] ?? 'Active') === 'Active';
            if ($allowed && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !empty($_POST['hc_action'])) {
                if (function_exists('check_token')) {
                    \check_token('WHMCS.default');
                }
                $key = (string) $_POST['hc_action'];
                $action = $this->group->action($key);
                if ($action !== null && $action->client) {
                    $input = [];
                    foreach ($action->inputs as $f) {
                        $input[$f['name']] = trim((string) ($_POST['hc_' . $f['name']] ?? ''));
                    }
                    $r = $this->runAction($params, $key, $input);
                    $data = [];
                    foreach ($r->data as $k => $v) {
                        $data[(string) $k] = is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                    $vars['hc_result'] = ['ok' => $r->ok, 'message' => $r->message, 'redirect' => $r->redirect, 'data' => $data];
                }
            }
            $vars['hc_overview'] = $this->group->overview($api, $remoteId, $methods);
            $vars['hc_sections'] = self::sections($vars['hc_overview']);
            if ($allowed) {
                foreach ($this->group->availableActions($methods, true) as $a) {
                    $vars['hc_actions'][] = [
                        'key' => $a->key,
                        'label' => $a->label(self::lang()),
                        'confirm' => $a->confirm,
                        'inputs' => array_map(static fn (array $f): array => ['name' => $f['name'], 'label' => str_starts_with(self::lang(), 'vi') ? $f['label']['vi'] : $f['label']['en'], 'type' => $f['type'], 'required' => $f['required']], $a->inputs),
                    ];
                }
            }
        } catch (ApiError $e) {
            $vars['hc_error'] = $e->summary();
        }

        return ['templatefile' => 'templates/clientarea', 'vars' => $vars];
    }

    /**
     * Overview data → titled key/value sections for a generic template. Nested lists are shown
     * one row per item; secrets never reach here (groups strip them).
     *
     * @param array<string, mixed> $overview
     * @return list<array{title: string, rows: list<array{0: string, 1: string}>}>
     */
    public static function sections(array $overview): array
    {
        $out = [];
        foreach ($overview as $title => $data) {
            $rows = [];
            foreach (is_array($data) ? $data : ['value' => $data] as $k => $v) {
                if (is_array($v)) {
                    $parts = [];
                    foreach ($v as $kk => $vv) {
                        $parts[] = (is_int($kk) ? '' : $kk . ': ') . (is_scalar($vv) || $vv === null ? (string) $vv : (string) json_encode($vv, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                    }
                    $v = implode(', ', $parts);
                } elseif (is_bool($v)) {
                    $v = $v ? 'yes' : 'no';
                }
                $text = (string) $v;
                if ($text === '' || Redactor::isSecretKey((string) $k)) {
                    continue;
                }
                $rows[] = [str_replace('_', ' ', (string) $k), mb_strlen($text) > 400 ? mb_substr($text, 0, 400) . '…' : $text];
            }
            if ($rows !== []) {
                $out[] = ['title' => str_replace('_', ' ', (string) $title), 'rows' => array_slice($rows, 0, 60)];
            }
        }

        return $out;
    }

    /**
     * Console URL as single sign-on, when the service offers one.
     *
     * @param array<string, mixed> $params
     * @return array{success: bool, redirectTo?: string, errorMsg?: string}
     */
    public function singleSignOn(array $params): array
    {
        $r = $this->runAction($params, 'console');

        return $r->ok && $r->redirect !== null ? ['success' => true, 'redirectTo' => $r->redirect] : ['success' => false, 'errorMsg' => $r->message];
    }

    /**
     * @param array<string, mixed> $params
     * @param callable(ApiClient, int, int, string): string $fn
     */
    private function withLink(array $params, callable $fn): string
    {
        $serviceId = (int) ($params['serviceid'] ?? 0);
        try {
            $api = ClientFactory::fromParams($params, $this->module);
            $env = $api->environment()->name();
            $link = Links::find(Links::SERVICE, $serviceId, $env);
            $remoteId = (int) ($link['remote_id'] ?? 0);
            if ($remoteId <= 0) {
                return 'HiTechCloud: this service is not linked to an upstream service (' . $api->environment()->label() . '). Run Create, or enter the upstream ID in the HiTechCloud tab.';
            }

            return $fn($api, $remoteId, $serviceId, $env);
        } catch (ApiError $e) {
            return $e->summary();
        }
    }

    /** @param array<string, mixed> $params */
    private function cycle(array $params): string
    {
        $fixed = (string) ($params['configoption2'] ?? 'auto');
        if ($fixed !== '' && $fixed !== 'auto' && isset(BillingCycle::CODES[$fixed])) {
            return $fixed;
        }
        $code = BillingCycle::code((string) ($params['model']->billingcycle ?? $params['billingcycle'] ?? 'Monthly'));

        return $code ?? 'm';
    }

    /**
     * WHMCS configurable options → upstream custom[] using the option map.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function customOptions(array $params): array
    {
        $map = [];
        foreach (preg_split('/\r?\n/', (string) ($params['configoption6'] ?? '')) ?: [] as $line) {
            if (str_contains($line, '=')) {
                [$name, $id] = array_map('trim', explode('=', $line, 2));
                if ($name !== '' && ctype_digit($id)) {
                    $map[mb_strtolower($name)] = $id;
                }
            }
        }
        $out = [];
        foreach ((array) ($params['configoptions'] ?? []) as $name => $value) {
            $id = $map[mb_strtolower((string) $name)] ?? null;
            if ($id !== null && $value !== '' && $value !== null) {
                $out[$id] = $value;
            }
        }

        return $out;
    }

    /** @param mixed $v */
    public static function on($v): bool
    {
        return in_array(strtolower((string) $v), ['on', '1', 'yes', 'true'], true);
    }

    public static function lang(): string
    {
        $l = strtolower((string) ($GLOBALS['_LANG']['locale'] ?? ($_SESSION['Language'] ?? 'english')));

        return str_starts_with($l, 'vi') ? 'vi' : 'en';
    }

    /** @param array<string, mixed> $params */
    private static function activity(string $message, array $params): void
    {
        if (function_exists('logActivity')) {
            \logActivity($message, (int) ($params['userid'] ?? 0));
        }
    }
}
