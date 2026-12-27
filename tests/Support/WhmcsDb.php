<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Tests\Support;

use HiTechCloud\Reseller\Whmcs\Db;
use PDO;

/** Fresh in-memory SQLite with the WHMCS tables the module touches, plus the module tables. */
final class WhmcsDb
{
    public static function reset(): PDO
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('CREATE TABLE tblproducts (id INTEGER PRIMARY KEY, gid INTEGER, name TEXT, servertype TEXT, configoption1 TEXT, hidden INTEGER DEFAULT 0)');
        $pdo->exec('CREATE TABLE tblproductgroups (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE tblhosting (id INTEGER PRIMARY KEY, userid INTEGER, packageid INTEGER, domainstatus TEXT, nextduedate TEXT)');
        $cols = '';
        foreach (['msetupfee', 'qsetupfee', 'ssetupfee', 'asetupfee', 'bsetupfee', 'tsetupfee', 'monthly', 'quarterly', 'semiannually', 'annually', 'biennially', 'triennially'] as $c) {
            $cols .= ', ' . $c . ' REAL DEFAULT -1';
        }
        $pdo->exec('CREATE TABLE tblpricing (id INTEGER PRIMARY KEY, type TEXT, currency INTEGER, relid INTEGER' . $cols . ')');
        Db::setPdo($pdo);
        Db::install();
        $GLOBALS['whmcs_calls'] = [];
        $GLOBALS['whmcs_localapi'] = [];

        return $pdo;
    }
}
