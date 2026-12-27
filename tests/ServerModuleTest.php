<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Tests;

use GuzzleHttp\Psr7\Response;
use HiTechCloud\Reseller\Tests\Support\MockApi;
use HiTechCloud\Reseller\Tests\Support\TestGroup;
use HiTechCloud\Reseller\Tests\Support\WhmcsDb;
use HiTechCloud\Reseller\Whmcs\ClientFactory;
use HiTechCloud\Reseller\Whmcs\Links;
use HiTechCloud\Reseller\Whmcs\ServerModule;
use HiTechCloud\Reseller\Whmcs\Settings;
use PHPUnit\Framework\TestCase;

final class ServerModuleTest extends TestCase
{
    private MockApi $api;
    private ServerModule $module;

    protected function setUp(): void
    {
        WhmcsDb::reset();
        Settings::forget();
        $this->api = new MockApi();
        ClientFactory::setTestHandler($this->api->handler(), static function (): void {
        });
        $this->module = new ServerModule(new TestGroup());
    }

    protected function tearDown(): void
    {
        ClientFactory::setTestHandler(null);
    }

    /** @return array<string, mixed> */
    private function params(array $extra = []): array
    {
        return $extra + [
            'serviceid' => 501,
            'userid' => 7,
            'serverpassword' => 'hbuat_testtokentesttoken',
            'serverhostname' => 'ote.hitechcloud.vn',
            'configoption1' => '4489',
            'configoption2' => 'auto',
            'configoption3' => 'local',
            'configoption4' => 'end',
            'configoption5' => 'on',
            'configoption7' => 'on',
            'billingcycle' => 'Annually',
            'domain' => '',
            'status' => 'Active',
        ];
    }

    public function testCreateOrdersPaysAndLinks(): void
    {
        $this->api->on('POST /order/4489', ['order_num' => 'ORD1', 'invoice_id' => 9001, 'items' => [['id' => 700000001]]])
            ->on('POST /invoice/9001/credit', ['success' => true]);

        self::assertSame('success', $this->module->create($this->params()));
        self::assertSame(['POST /order/4489', 'POST /invoice/9001/credit'], $this->api->calls());
        self::assertSame('a', $this->api->bodyOf('POST /order/4489')['cycle']);
        $this->assertBearer('hbuat_testtokentesttoken');
        $link = Links::find(Links::SERVICE, 501, 'ote');
        self::assertNotNull($link);
        self::assertSame(700000001, (int) $link['remote_id']);
        self::assertSame(1, (int) $link['paid']);
    }

    public function testCreateTwiceNeverOrdersTwice(): void
    {
        $this->api->on('POST /order/4489', ['order_num' => 'ORD1', 'invoice_id' => 9001, 'items' => [['id' => 700000001]]])
            ->on('POST /invoice/9001/credit', ['error' => ['not enough credit']]);

        $first = $this->module->create($this->params());
        self::assertStringContainsString('not paid', $first);
        self::assertStringContainsString('not enough credit', $first);

        $this->api->on('POST /invoice/9001/credit', ['success' => true]);
        self::assertSame('success', $this->module->create($this->params()));
        self::assertSame(1, count(array_filter($this->api->calls(), static fn ($c) => $c === 'POST /order/4489')));
    }

    public function testCreateWithoutProductIdIsAClearError(): void
    {
        $out = $this->module->create($this->params(['configoption1' => '']));
        self::assertStringContainsString('upstream product ID', $out);
        self::assertSame([], $this->api->calls());
    }

    public function testApiErrorInHttp200IsNotSuccess(): void
    {
        $this->api->on('POST /order/4489', ['error' => ['Product out of stock']]);
        $out = $this->module->create($this->params());
        self::assertNotSame('success', $out);
        self::assertStringContainsString('out of stock', $out);
        self::assertNull(Links::find(Links::SERVICE, 501, 'ote'));
    }

    public function testSuspendIsLocalAndSaysSo(): void
    {
        $this->link(700000001);
        self::assertSame('success', $this->module->suspend($this->params()));
        self::assertSame([], $this->api->calls());
        self::assertStringContainsString('suspended locally', (string) Links::find(Links::SERVICE, 501, 'ote')['note']);
    }

    public function testTerminateRequestsCancellationAtEndOfPeriod(): void
    {
        $this->link(700000001);
        $this->api->on('GET /service/700000001', ['service' => ['id' => 700000001, 'status' => 'Active']])
            ->on('POST /service/700000001/cancel', ['success' => true]);
        self::assertSame('success', $this->module->terminate($this->params()));
        $body = $this->api->bodyOf('POST /service/700000001/cancel');
        self::assertFalse($body['immediate']);
    }

    public function testTerminateSkipsAlreadyCancelled(): void
    {
        $this->link(700000001);
        $this->api->on('GET /service/700000001', ['service' => ['id' => 700000001, 'status' => 'Cancelled']]);
        self::assertSame('success', $this->module->terminate($this->params()));
        self::assertSame(['GET /service/700000001'], $this->api->calls());
    }

    public function testUnlinkedServiceIsRefused(): void
    {
        self::assertStringContainsString('not linked', $this->module->terminate($this->params()));
    }

    public function testRenewPaysRenewalInvoice(): void
    {
        $this->link(700000001);
        $this->api->on('POST /service/700000001/renew', ['invoice_id' => 9100])->on('POST /invoice/9100/credit', ['success' => true]);
        self::assertSame('success', $this->module->renew($this->params()));
    }

    public function testChangePackageRefusedWhenNotOffered(): void
    {
        $this->link(700000001);
        $this->api->on('GET /service/700000001/upgrade', ['upgrades' => [['id' => 1111]]]);
        $out = $this->module->changePackage($this->params(['configoption1' => '2222']));
        self::assertStringContainsString('does not offer', $out);
        self::assertNotContains('POST /service/700000001/upgrade', $this->api->calls());
    }

    public function testChangePackageRequestsUpgradeWhenOffered(): void
    {
        $this->link(700000001);
        $this->api->on('GET /service/700000001/upgrade', ['upgrades' => [['id' => 2222]]])
            ->on('POST /service/700000001/upgrade', ['success' => true]);
        self::assertSame('success', $this->module->changePackage($this->params(['configoption1' => '2222'])));
        self::assertSame(2222, $this->api->bodyOf('POST /service/700000001/upgrade')['package']);
    }

    public function testActionsFollowServiceMethods(): void
    {
        $this->link(700000001);
        $this->api->on('GET /service/700000001/methods', ['methods' => [['method' => 'POST', 'route' => '/service/@id/reboot']]])
            ->on('POST /service/700000001/reboot', ['success' => true]);
        $buttons = $this->module->adminButtons();
        self::assertContains('action_reboot', $buttons);
        self::assertNotContains('action_rename', $buttons, 'actions needing input are client-area only');
        self::assertSame('success', $this->module->runAction($this->params(), 'reboot')->whmcs());
        $res = $this->module->runAction($this->params(), 'admin_only');
        self::assertFalse($res->ok, 'route not listed for this service → refused, not faked');
    }

    public function testClientAreaRunsActionAndHidesAdminOnly(): void
    {
        $this->link(700000001);
        $this->api->on('GET /service/700000001/methods', ['methods' => [
            ['method' => 'POST', 'route' => '/service/@id/reboot'],
            ['method' => 'POST', 'route' => '/service/@id/reset'],
        ]])
            ->on('GET /service/700000001', ['service' => ['id' => 700000001, 'status' => 'Active', 'password' => 'secret!', 'domain' => 'x.example']])
            ->on('POST /service/700000001/reboot', ['success' => true]);
        $_POST = ['hc_action' => 'reboot', 'token' => 'test-token'];
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $out = $this->module->clientArea($this->params());
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
        self::assertSame('templates/clientarea', $out['templatefile']);
        $keys = array_column($out['vars']['hc_actions'], 'key');
        self::assertContains('reboot', $keys);
        self::assertNotContains('admin_only', $keys);
        self::assertTrue($out['vars']['hc_result']['ok']);
        self::assertStringNotContainsString('secret!', (string) json_encode($out['vars']));
    }

    public function testRateLimitIsReported(): void
    {
        $this->link(700000001);
        $this->api->on('POST /service/700000001/renew', static fn () => new Response(429, ['Retry-After' => '0', 'Content-Type' => 'application/json'], '{"error":["too_many_requests"]}'));
        $out = $this->module->renew($this->params());
        self::assertNotSame('success', $out);
    }

    public function testTestConnection(): void
    {
        $this->api->on('GET /details', ['client' => ['id' => 1, 'email' => 'reseller@example.com']]);
        self::assertTrue($this->module->testConnection($this->params())['success']);
        $bad = (new MockApi())->on('GET /details', static fn () => new Response(401, ['Content-Type' => 'application/json'], '{"error":["unauthorized"]}'));
        ClientFactory::setTestHandler($bad->handler(), static function (): void {
        });
        self::assertFalse($this->module->testConnection($this->params())['success']);
    }

    private function link(int $remote): void
    {
        Links::save(Links::SERVICE, 501, 'ote', ['remote_id' => $remote, 'paid' => 1]);
    }

    private function assertBearer(string $token): void
    {
        $h = $this->api->requests[0]['headers']['Authorization'][0] ?? '';
        self::assertSame('Bearer ' . $token, $h);
    }
}
