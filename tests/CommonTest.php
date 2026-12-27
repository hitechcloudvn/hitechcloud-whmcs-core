<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Tests;

use HiTechCloud\Reseller\BillingCycle;
use HiTechCloud\Reseller\DomainRegistrar;
use HiTechCloud\Reseller\Environment;
use HiTechCloud\Reseller\Pricing;
use HiTechCloud\Reseller\Redactor;
use HiTechCloud\Reseller\StatusMap;
use PHPUnit\Framework\TestCase;

final class CommonTest extends TestCase
{
    public function testEnvironmentDefaultsToProductionAndRecognisesOte(): void
    {
        self::assertSame('production', Environment::fromString('')->name());
        self::assertSame('production', Environment::fromString('api.hitechcloud.vn')->name());
        self::assertSame('ote', Environment::fromString('ote.hitechcloud.vn')->name());
        self::assertSame('ote', Environment::fromString('sandbox')->name());
        self::assertSame('https://ote.hitechcloud.vn/api', Environment::ote()->baseUrl());
        self::assertSame('https://api.hitechcloud.vn/api', Environment::production()->baseUrl());
        self::assertTrue(Environment::isOteId(700000123));
        self::assertFalse(Environment::isOteId(567300));
    }

    public function testRedactorMasksTokensAndSecretKeys(): void
    {
        $out = Redactor::redact(['password' => 'p', 'token' => 'hbuat_testtokenredactme', 'note' => 'Bearer hbuat_testtokenredactme', 'name' => 'ok']);
        self::assertIsArray($out);
        self::assertNotSame('p', $out['password']);
        self::assertStringNotContainsString('testtokenredactme', (string) json_encode($out));
        self::assertSame('ok', $out['name']);
    }

    public function testPricingRoundsUpToStep(): void
    {
        $p = new Pricing(20.0, 0.0, 1000.0);
        self::assertSame(120000.0, $p->sell(100000));
        self::assertSame(13000.0, $p->sell(10001));
        self::assertSame(0.0, $p->sell(0));
    }

    public function testBillingCycleCodes(): void
    {
        self::assertSame('m', BillingCycle::code('Monthly'));
        self::assertSame('a', BillingCycle::code('Annually'));
        self::assertSame('t', BillingCycle::code('Triennially'));
        self::assertSame(12, BillingCycle::months('a'));
        self::assertNull(BillingCycle::code('Free Account'));
    }

    public function testStatusMap(): void
    {
        self::assertSame(StatusMap::ACTIVE, StatusMap::service('Active'));
        self::assertSame(StatusMap::TERMINATED, StatusMap::service('Terminated'));
        self::assertTrue(StatusMap::isFinal(StatusMap::service('Cancelled')));
        self::assertFalse(StatusMap::isFinal(StatusMap::service('Suspended')));
        $f = StatusMap::domainFlags('Expired');
        self::assertTrue($f['expired']);
    }

    public function testRegistrarLockStateReadsUserApiShape(): void
    {
        // GET /domain/@id/reglock answers {"success": true, "registrar_lock": ...}
        self::assertTrue(DomainRegistrar::lockState(['success' => true, 'registrar_lock' => true]));
        self::assertTrue(DomainRegistrar::lockState(['success' => true, 'registrar_lock' => '1']));
        self::assertTrue(DomainRegistrar::lockState(['success' => true, 'registrar_lock' => 'locked']));
        self::assertFalse(DomainRegistrar::lockState(['success' => true, 'registrar_lock' => false]));
        self::assertFalse(DomainRegistrar::lockState(['success' => true, 'registrar_lock' => '0']));
        self::assertFalse(DomainRegistrar::lockState(['success' => true, 'registrar_lock' => 0]));
        self::assertNull(DomainRegistrar::lockState(['success' => true, 'registrar_lock' => null]));
        self::assertNull(DomainRegistrar::lockState(['success' => true]), 'success alone says nothing about the lock');
        // older shapes stay accepted
        self::assertTrue(DomainRegistrar::lockState(['reglock' => true]));
        self::assertFalse(DomainRegistrar::lockState(['lock' => 'unlocked']));
    }
}
