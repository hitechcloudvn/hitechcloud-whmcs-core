<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Whmcs;

use PDO;

/**
 * PDO access to the WHMCS database. In WHMCS the connection comes from Capsule; tests inject
 * an SQLite PDO. Only portable SQL is used (no MySQL-only upserts) so both work.
 */
final class Db
{
    public const SETTINGS = 'mod_hitechcloud_settings';
    public const LINKS = 'mod_hitechcloud_links';

    private static ?PDO $pdo = null;

    public static function setPdo(?PDO $pdo): void
    {
        self::$pdo = $pdo;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            if (!class_exists('\WHMCS\Database\Capsule')) {
                throw new \RuntimeException('WHMCS database connection is not available');
            }
            self::$pdo = \WHMCS\Database\Capsule::connection()->getPdo();
            self::$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        }

        return self::$pdo;
    }

    /**
     * @param array<string|int, mixed> $args
     * @return list<array<string, mixed>>
     */
    public static function all(string $sql, array $args = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);
        return array_values($st->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string|int, mixed> $args
     * @return array<string, mixed>|null
     */
    public static function one(string $sql, array $args = []): ?array
    {
        $rows = self::all($sql, $args);

        return $rows[0] ?? null;
    }

    /** @param array<string|int, mixed> $args */
    public static function exec(string $sql, array $args = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($args);

        return $st->rowCount();
    }

    public static function driver(): string
    {
        return (string) self::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    public static function install(): void
    {
        $sqlite = self::driver() === 'sqlite';
        $pk = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $tail = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        self::pdo()->exec('CREATE TABLE IF NOT EXISTS ' . self::SETTINGS . ' (
            name VARCHAR(64) NOT NULL PRIMARY KEY,
            value TEXT NULL,
            updated_at DATETIME NULL
        )' . $tail);
        self::pdo()->exec('CREATE TABLE IF NOT EXISTS ' . self::LINKS . ' (
            id ' . $pk . ',
            kind VARCHAR(16) NOT NULL,
            local_id INT NOT NULL,
            ref VARCHAR(64) NOT NULL DEFAULT \'\',
            environment VARCHAR(16) NOT NULL,
            remote_id BIGINT NULL,
            product_id INT NULL,
            order_num BIGINT NULL,
            invoice_id BIGINT NULL,
            paid TINYINT NOT NULL DEFAULT 0,
            remote_status VARCHAR(32) NULL,
            remote_next_due DATE NULL,
            last_sync DATETIME NULL,
            note TEXT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL
        )' . $tail);
        $index = 'CREATE UNIQUE INDEX ' . ($sqlite ? 'IF NOT EXISTS ' : '') . 'mod_hitechcloud_links_key ON ' . self::LINKS . ' (kind, local_id, ref, environment)';
        try {
            self::pdo()->exec($index);
        } catch (\PDOException $e) {
            // MySQL has no IF NOT EXISTS for indexes: an existing index is the expected case on upgrade.
            if (stripos($e->getMessage(), 'Duplicate') === false && stripos($e->getMessage(), 'exists') === false) {
                throw $e;
            }
        }
    }

    public static function now(): string
    {
        return date('Y-m-d H:i:s');
    }
}
