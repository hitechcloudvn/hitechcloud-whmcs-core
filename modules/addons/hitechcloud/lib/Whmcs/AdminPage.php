<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Whmcs;

use HiTechCloud\Reseller\ApiError;
use HiTechCloud\Reseller\Catalog;
use HiTechCloud\Reseller\Environment;
use HiTechCloud\Reseller\PasswordLogin;

/**
 * Addons → HiTechCloud Reseller. Tabs: overview (connection, balance), settings, password+2FA
 * login, product import, links, sync. Every POST is CSRF-checked by WHMCS (check_token) and
 * every value echoed is escaped.
 */
final class AdminPage
{
    private string $base;

    public function __construct(string $moduleLink)
    {
        $this->base = $moduleLink;
    }

    public function render(): string
    {
        $tab = preg_replace('/[^a-z]/', '', (string) ($_GET['tab'] ?? 'overview')) ?: 'overview';
        $flash = '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (function_exists('check_token')) {
                \check_token('WHMCS.admin.default');
            }
            $flash = $this->handlePost((string) ($_POST['hc_do'] ?? ''));
        }
        $html = '<div class="hitechcloud-reseller">' . $this->nav($tab);
        if ($flash !== '') {
            $html .= '<div class="alert alert-info">' . $this->e($flash) . '</div>';
        }
        switch ($tab) {
            case 'settings':
                $html .= $this->settings();
                break;
            case 'login':
                $html .= $this->login();
                break;
            case 'import':
                $html .= $this->import();
                break;
            case 'links':
                $html .= $this->links();
                break;
            default:
                $html .= $this->overview();
        }

        return $html . '</div>';
    }

    private function handlePost(string $do): string
    {
        try {
            switch ($do) {
                case 'save':
                    foreach (array_keys(Settings::DEFAULTS) as $k) {
                        if (array_key_exists($k, $_POST)) {
                            Settings::set($k, trim((string) $_POST[$k]));
                        }
                    }
                    foreach (['auto_pay', 'sync_status', 'sync_next_due', 'sync_prices', 'mirror_cancelled', 'log_calls'] as $k) {
                        Settings::set($k, isset($_POST[$k]) ? '1' : '0');
                    }
                    $token = trim((string) ($_POST['api_token'] ?? ''));
                    if ($token !== '') {
                        Settings::set('api_token', $token);
                        Settings::set('refresh_token', '');
                    }

                    return 'Saved.';
                case 'login':
                    $env = Environment::fromString((string) ($_POST['environment'] ?? 'ote'));
                    $r = (new PasswordLogin($env, ClientFactory::sdkOptions()))->start((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
                    if ($r['done']) {
                        self::storePair($env, $r);

                        return 'Signed in. Token pair stored (encrypted).';
                    }
                    $_SESSION['hitechcloud_mfa'] = ['token' => $r['mfa_token'] ?? '', 'env' => $env->name(), 'methods' => $r['methods'] ?? []];

                    return 'Second factor required. Enter the code from your authenticator app, or send a code by e-mail.';
                case 'mfa_send':
                    $m = (array) ($_SESSION['hitechcloud_mfa'] ?? []);
                    (new PasswordLogin(Environment::fromString((string) ($m['env'] ?? '')), ClientFactory::sdkOptions()))->sendCode((string) ($m['token'] ?? ''), (string) ($_POST['method'] ?? ''));

                    return 'Code sent.';
                case 'mfa':
                    $m = (array) ($_SESSION['hitechcloud_mfa'] ?? []);
                    $env = Environment::fromString((string) ($m['env'] ?? ''));
                    self::storePair($env, (new PasswordLogin($env, ClientFactory::sdkOptions()))->finish((string) ($m['token'] ?? ''), (string) ($_POST['code'] ?? '')));
                    unset($_SESSION['hitechcloud_mfa']);

                    return 'Signed in. Token pair stored (encrypted).';
                case 'import':
                    $ids = array_values(array_filter(array_map('intval', (array) ($_POST['products'] ?? []))));
                    $module = preg_replace('/[^a-z0-9_]/', '', (string) ($_POST['module'] ?? ''));
                    if ($ids === [] || $module === '' || !str_starts_with((string) $module, 'hitechcloud_')) {
                        return 'Choose at least one product and a module.';
                    }
                    $importer = new ProductImporter(ClientFactory::fromSettings(), Settings::pricing(), (int) Settings::get('currency_id'), Settings::float('exchange_rate'));
                    $r = $importer->import($ids, (int) ($_POST['gid'] ?? 0), (string) $module);

                    return sprintf('Created %d, updated %d. %s', count($r['created']), count($r['updated']), implode(' | ', array_merge($r['created'], $r['skipped'])));
                case 'sync':
                    $r = Sync::run(Sync::installedModules());

                    return sprintf('Checked %d, changed %d, warnings %d, errors %d, products re-priced %d. %s', $r['checked'], $r['changed'], count($r['warnings']), count($r['errors']), $r['prices'], implode(' | ', array_slice(array_merge($r['errors'], $r['warnings']), 0, 10)));
            }
        } catch (ApiError $e) {
            return $e->summary();
        } catch (\Throwable $e) {
            return 'Error: ' . $e->getMessage();
        }

        return '';
    }

    /** @param array{token?: string, refresh?: string} $pair */
    private static function storePair(Environment $env, array $pair): void
    {
        Settings::set('environment', $env->name());
        Settings::set('api_token', (string) ($pair['token'] ?? ''));
        Settings::set('refresh_token', (string) ($pair['refresh'] ?? ''));
    }

    private function nav(string $active): string
    {
        $tabs = ['overview' => 'Tổng quan / Overview', 'settings' => 'Cấu hình / Settings', 'login' => 'Đăng nhập 2FA / Login', 'import' => 'Nhập sản phẩm / Import', 'links' => 'Liên kết / Links'];
        $out = '<ul class="nav nav-tabs" style="margin-bottom:15px">';
        foreach ($tabs as $k => $label) {
            $out .= '<li' . ($k === $active ? ' class="active"' : '') . '><a href="' . $this->e($this->base . '&tab=' . $k) . '">' . $this->e($label) . '</a></li>';
        }

        return $out . '</ul>';
    }

    private function overview(): string
    {
        $c = Settings::credentials();
        $html = '<table class="table table-condensed" style="max-width:760px">';
        $html .= $this->row('Environment', $c->environment->label() . ' — ' . $c->environment->baseUrl());
        $html .= $this->row('API token', $c->isConfigured() ? ($c->isPersonalAccessToken() ? 'Personal access token ' : 'JWT (password login) ') . $c->hint() : 'not configured');
        $html .= $this->row('Last sync', Settings::get('last_sync') ?: 'never');
        if ($c->isConfigured()) {
            try {
                $api = ClientFactory::fromSettings();
                $details = $api->get('/details');
                $client = (array) ($details['client'] ?? []);
                $html .= $this->row('Account', trim(($client['companyname'] ?? '') . ' ' . ($client['email'] ?? '')) ?: 'connected');
                try {
                    $b = $api->get('/balance');
                    $d = (array) ($b['details'] ?? []);
                    $html .= $this->row('Credit / unpaid', ($d['acc_credit'] ?? '?') . ' / ' . ($d['acc_balance'] ?? '?') . ' ' . ($d['currency'] ?? ''));
                } catch (ApiError $e) {
                    $html .= $this->row('Balance', $e->getMessage());
                }
            } catch (ApiError $e) {
                $html .= $this->row('Connection', $e->summary());
            }
        }
        $html .= '</table>';
        $html .= '<form method="post" action="' . $this->e($this->base) . '">' . $this->token() . '<input type="hidden" name="hc_do" value="sync"><button class="btn btn-default">Sync now</button></form>';

        return $html;
    }

    private function settings(): string
    {
        $s = Settings::all() + Settings::DEFAULTS;
        $env = Settings::environment()->name();
        $f = '<form method="post" action="' . $this->e($this->base . '&tab=settings') . '" style="max-width:760px">' . $this->token() . '<input type="hidden" name="hc_do" value="save">';
        $f .= '<div class="form-group"><label>Environment</label><select name="environment" class="form-control"><option value="ote"' . ($env === 'ote' ? ' selected' : '') . '>OTE sandbox — ote.hitechcloud.vn (writes are simulated)</option><option value="production"' . ($env === 'production' ? ' selected' : '') . '>Production — api.hitechcloud.vn (real orders)</option></select></div>';
        $f .= '<div class="form-group"><label>API token (hbuat_…)</label><input type="password" name="api_token" class="form-control" autocomplete="new-password" placeholder="' . $this->e(Settings::credentials()->hint() ?: 'paste a personal access token') . '"><p class="help-block">Leave empty to keep the stored token. Stored encrypted with WHMCS encrypt().</p></div>';
        foreach (['markup_percent' => 'Markup %', 'markup_fixed' => 'Fixed markup', 'round_to' => 'Round prices up to', 'currency_id' => 'WHMCS currency ID for imported prices', 'exchange_rate' => 'Exchange rate (1 upstream unit = ? WHMCS units)', 'sync_batch' => 'Services per sync run'] as $k => $label) {
            $f .= '<div class="form-group"><label>' . $this->e($label) . '</label><input type="text" name="' . $k . '" class="form-control" value="' . $this->e($s[$k] ?? '') . '"></div>';
        }
        foreach (['auto_pay' => 'Auto-pay upstream invoices from credit', 'sync_status' => 'Record upstream status daily', 'sync_next_due' => 'Copy upstream next due date onto WHMCS services', 'mirror_cancelled' => 'Mark WHMCS service Cancelled when upstream is cancelled/terminated', 'sync_prices' => 'Re-price imported products daily', 'log_calls' => 'Write API calls to the WHMCS module log (tokens masked)'] as $k => $label) {
            $f .= '<div class="checkbox"><label><input type="checkbox" name="' . $k . '" value="1"' . (($s[$k] ?? '0') === '1' ? ' checked' : '') . '> ' . $this->e($label) . '</label></div>';
        }

        return $f . '<button class="btn btn-primary">Save</button></form>';
    }

    private function login(): string
    {
        $m = (array) ($_SESSION['hitechcloud_mfa'] ?? []);
        $html = '<p style="max-width:760px">A personal access token (Settings tab) is recommended for modules and cron. Use this only if you cannot create one: the password is not stored; the JWT pair is, encrypted, and refreshes itself.</p>';
        if (!empty($m['token'])) {
            $html .= '<form method="post" action="' . $this->e($this->base . '&tab=login') . '" class="form-inline">' . $this->token() . '<input type="hidden" name="hc_do" value="mfa"><input type="text" name="code" class="form-control" placeholder="2FA code" autocomplete="one-time-code"> <button class="btn btn-primary">Verify</button></form>';
            $html .= '<form method="post" action="' . $this->e($this->base . '&tab=login') . '" style="margin-top:8px">' . $this->token() . '<input type="hidden" name="hc_do" value="mfa_send"><input type="hidden" name="method" value="email"><button class="btn btn-default btn-sm">Send code by e-mail</button></form>';

            return $html;
        }

        return $html . '<form method="post" action="' . $this->e($this->base . '&tab=login') . '" style="max-width:420px">' . $this->token() . '<input type="hidden" name="hc_do" value="login">'
            . '<div class="form-group"><label>Environment</label><select name="environment" class="form-control"><option value="ote">OTE</option><option value="production">Production</option></select></div>'
            . '<div class="form-group"><label>E-mail</label><input type="email" name="email" class="form-control" autocomplete="username"></div>'
            . '<div class="form-group"><label>Password</label><input type="password" name="password" class="form-control" autocomplete="current-password"></div>'
            . '<button class="btn btn-primary">Sign in</button></form>';
    }

    private function import(): string
    {
        try {
            $catalog = new Catalog(ClientFactory::fromSettings());
            $categories = $catalog->categories();
        } catch (ApiError $e) {
            return '<div class="alert alert-danger">' . $this->e($e->summary()) . '</div>';
        }
        $cat = (int) ($_GET['cat'] ?? ($categories[0]['id'] ?? 0));
        $html = '<form method="get" class="form-inline" style="margin-bottom:10px"><input type="hidden" name="module" value="hitechcloud"><input type="hidden" name="tab" value="import"><select name="cat" class="form-control" onchange="this.form.submit()">';
        foreach ($categories as $c) {
            $html .= '<option value="' . $c['id'] . '"' . ($c['id'] === $cat ? ' selected' : '') . '>' . $this->e($c['name']) . '</option>';
        }
        $html .= '</select></form>';
        if ($cat <= 0) {
            return $html;
        }
        try {
            $products = $catalog->products($cat);
        } catch (ApiError $e) {
            return $html . '<div class="alert alert-danger">' . $this->e($e->summary()) . '</div>';
        }
        $pricing = Settings::pricing();
        $rate = Settings::float('exchange_rate') ?: 1.0;
        $html .= '<form method="post" action="' . $this->e($this->base . '&tab=import&cat=' . $cat) . '">' . $this->token() . '<input type="hidden" name="hc_do" value="import">';
        $html .= '<table class="table table-condensed"><tr><th></th><th>ID</th><th>Product</th><th>Cost → sell (monthly / annually, ×' . $this->e((string) $rate) . ', +' . $this->e((string) $pricing->markupPercent()) . '%)</th></tr>';
        foreach ($products as $p) {
            $m = $p['prices']['m']['price'] ?? null;
            $a = $p['prices']['a']['price'] ?? null;
            $price = ($m !== null ? number_format($m) . ' → ' . number_format($pricing->sell($m * $rate)) : '-') . ' / ' . ($a !== null ? number_format($a) . ' → ' . number_format($pricing->sell($a * $rate)) : '-');
            $html .= '<tr><td><input type="checkbox" name="products[]" value="' . $p['id'] . '"></td><td>' . $p['id'] . '</td><td>' . $this->e($p['name']) . '</td><td>' . $this->e($price) . '</td></tr>';
        }
        $html .= '</table><div class="form-inline">Module <select name="module" class="form-control">';
        foreach ($this->serverModules() as $mod) {
            $html .= '<option value="' . $this->e($mod) . '">' . $this->e($mod) . '</option>';
        }
        $html .= '</select> WHMCS product group <select name="gid" class="form-control">';
        foreach (Db::all('SELECT id, name FROM tblproductgroups ORDER BY ' . (Db::driver() === 'sqlite' ? 'id' : '`order`')) as $g) {
            $html .= '<option value="' . (int) $g['id'] . '">' . $this->e((string) $g['name']) . '</option>';
        }

        return $html . '</select> <button class="btn btn-primary">Import (hidden)</button></div></form>';
    }

    private function links(): string
    {
        $env = Settings::environment()->name();
        $rows = Db::all('SELECT * FROM ' . Db::LINKS . ' WHERE environment = ? ORDER BY id DESC LIMIT 200', [$env]);
        $html = '<table class="table table-condensed"><tr><th>Kind</th><th>WHMCS ID</th><th>HiTechCloud ID</th><th>Status</th><th>Next due</th><th>Invoice</th><th>Last sync</th></tr>';
        foreach ($rows as $r) {
            $html .= '<tr><td>' . $this->e($r['kind']) . '</td><td>' . (int) $r['local_id'] . '</td><td>' . $this->e($r['remote_id'] ?? '') . '</td><td>' . $this->e($r['remote_status'] ?? '') . '</td><td>' . $this->e($r['remote_next_due'] ?? '') . '</td><td>' . $this->e(($r['invoice_id'] ?? '') . (!empty($r['paid']) ? ' paid' : '')) . '</td><td>' . $this->e($r['last_sync'] ?? '') . '</td></tr>';
        }

        return $html . '</table>';
    }

    /** @return list<string> */
    private function serverModules(): array
    {
        $dir = defined('ROOTDIR') ? ROOTDIR . '/modules/servers' : '';
        $out = [];
        foreach ($dir !== '' ? (glob($dir . '/hitechcloud_*', GLOB_ONLYDIR) ?: []) : [] as $path) {
            $out[] = basename($path);
        }

        return $out;
    }

    private function row(string $k, string $v): string
    {
        return '<tr><th style="width:220px">' . $this->e($k) . '</th><td>' . $this->e($v) . '</td></tr>';
    }

    private function token(): string
    {
        return function_exists('generate_token') ? (string) \generate_token('form') : '';
    }

    /** @param mixed $v */
    private function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    }
}
