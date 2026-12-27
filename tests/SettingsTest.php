<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Tests;

use HiTechCloud\Reseller\Tests\Support\WhmcsDb;
use HiTechCloud\Reseller\Whmcs\Db;
use HiTechCloud\Reseller\Whmcs\Settings;
use PHPUnit\Framework\TestCase;

final class SettingsTest extends TestCase
{
    protected function setUp(): void
    {
        WhmcsDb::reset();
        Settings::forget();
    }

    public function testTokenIsStoredEncryptedAndReadBack(): void
    {
        Settings::set('api_token', 'hbuat_secretsecretsecret');
        $row = Db::one('SELECT value FROM ' . Db::SETTINGS . ' WHERE name = ?', ['api_token']);
        self::assertNotNull($row);
        self::assertStringNotContainsString('secretsecret', (string) $row['value']);
        Settings::forget();
        self::assertSame('hbuat_secretsecretsecret', Settings::get('api_token'));
        self::assertTrue(Settings::credentials()->isPersonalAccessToken());
    }

    public function testDefaultsAreOteAndTwentyPercent(): void
    {
        self::assertSame('ote', Settings::environment()->name());
        self::assertSame(20.0, Settings::pricing()->markupPercent());
        self::assertFalse(Settings::credentials()->isConfigured());
    }
}
