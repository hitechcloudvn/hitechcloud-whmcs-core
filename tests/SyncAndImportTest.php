<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Tests;

use HiTechCloud\Reseller\Pricing;
use HiTechCloud\Reseller\Tests\Support\MockApi;
use HiTechCloud\Reseller\Tests\Support\WhmcsDb;
use HiTechCloud\Reseller\Whmcs\ClientFactory;
use HiTechCloud\Reseller\Whmcs\Db;
use HiTechCloud\Reseller\Whmcs\Links;
use HiTechCloud\Reseller\Whmcs\ProductImporter;
use HiTechCloud\Reseller\Whmcs\Settings;
use HiTechCloud\Reseller\Whmcs\Sync;
use PHPUnit\Framework\TestCase;

final class SyncAndImportTest extends TestCase
{
    private MockApi $api;

    protected function setUp(): void
    {
        WhmcsDb::reset();
        Settings::forget();
        Settings::set('api_token', 'hbuat_testtokentesttoken');
        $this->api = new MockApi();
        ClientFactory::setTestHandler($this->api->handler(), static function (): void {
        });
    }

    protected function tearDown(): void
    {
        ClientFactory::setTestHandler(null);
    }

    public function testImportCreatesHiddenProductWithMarkup(): void
    {
        $this->api->on('GET /category', ['categories' => [['id' => 1, 'name' => 'Cloud', 'subcategories' => [['id' => 5, 'name' => 'Storage']]]]])
            ->on('GET /category/1/product', ['products' => []]);
        $this->api->on('GET /category/5/product', ['products' => [['id' => 4489, 'name' => 'Object Storage 50GB', 'periods' => [
            ['title' => 'Monthly', 'value' => 'm', 'price' => '100000', 'setup' => '0'],
            ['title' => 'Annually', 'value' => 'a', 'price' => '1000000', 'setup' => '0'],
        ]]]]);
        $GLOBALS['whmcs_localapi']['AddProduct'] = static function (array $v): array {
            Db::exec('INSERT INTO tblproducts (id, gid, name, hidden) VALUES (?, ?, ?, ?)', [42, $v['gid'], $v['name'], (int) $v['hidden']]);

            return ['result' => 'success', 'pid' => 42];
        };
        $importer = new ProductImporter(ClientFactory::fromSettings(), new Pricing(20, 0, 1000), 1, 1.0);
        $r = $importer->import([4489], 3, 'hitechcloud_storage');
        self::assertCount(1, $r['created']);
        $p = Db::one('SELECT * FROM tblproducts WHERE id = 42');
        self::assertSame('4489', (string) $p['configoption1']);
        self::assertSame('hitechcloud_storage', $p['servertype']);
        self::assertSame(1, (int) $p['hidden']);
        $price = Db::one("SELECT * FROM tblpricing WHERE type = 'product' AND relid = 42");
        self::assertSame(120000.0, (float) $price['monthly']);
        self::assertSame(1200000.0, (float) $price['annually']);
        self::assertSame(-1.0, (float) $price['quarterly']);

        $again = $importer->import([4489], 3, 'hitechcloud_storage');
        self::assertCount(0, $again['created']);
        self::assertCount(1, $again['updated']);
    }

    public function testSyncRecordsStatusAndWarnsOnEarlierDueDate(): void
    {
        Db::exec("INSERT INTO tblproducts (id, servertype, configoption1) VALUES (1, 'hitechcloud_storage', '4489')");
        Db::exec("INSERT INTO tblhosting (id, userid, packageid, domainstatus, nextduedate) VALUES (501, 7, 1, 'Active', '2027-06-01')");
        Links::save(Links::SERVICE, 501, 'ote', ['remote_id' => 700000001]);
        $this->api->on('GET /service/700000001', ['service' => ['id' => 700000001, 'status' => 'Active', 'next_due' => '2027-01-15']]);
        $r = Sync::run(['hitechcloud_storage']);
        self::assertSame(1, $r['checked']);
        self::assertNotEmpty($r['warnings']);
        $link = Links::find(Links::SERVICE, 501, 'ote');
        self::assertSame('2027-01-15', $link['remote_next_due']);
        self::assertSame('Active', $link['remote_status']);
        self::assertSame([], array_column($GLOBALS['whmcs_calls']['localAPI'] ?? [], 0), 'next due date is not changed unless enabled');
    }

    public function testSyncMirrorsCancelledWhenEnabled(): void
    {
        Settings::set('mirror_cancelled', '1');
        Db::exec("INSERT INTO tblproducts (id, servertype, configoption1) VALUES (1, 'hitechcloud_storage', '4489')");
        Db::exec("INSERT INTO tblhosting (id, userid, packageid, domainstatus, nextduedate) VALUES (501, 7, 1, 'Active', '2027-06-01')");
        Links::save(Links::SERVICE, 501, 'ote', ['remote_id' => 700000001]);
        $this->api->on('GET /service/700000001', ['service' => ['id' => 700000001, 'status' => 'Terminated']]);
        Sync::run(['hitechcloud_storage']);
        $calls = $GLOBALS['whmcs_calls']['localAPI'] ?? [];
        self::assertSame('UpdateClientProduct', $calls[0][0] ?? null);
        self::assertSame('Cancelled', $calls[0][1]['status'] ?? null);
    }
}
