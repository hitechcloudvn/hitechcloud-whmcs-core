<?php

declare(strict_types=1);

namespace HiTechCloud\Reseller\Whmcs;

/**
 * Which upstream object belongs to which local one. Kept out of tblhosting.username (an
 * editable "Username" field in the admin UI) so a manual edit cannot silently break the link,
 * and keyed by environment so an OTE test never points at a production object or vice versa.
 */
final class Links
{
    public const SERVICE = 'service';
    public const DOMAIN = 'domain';
    public const CONTACT = 'contact';

    /** @return array<string, mixed>|null */
    public static function find(string $kind, int $localId, string $environment, string $ref = ''): ?array
    {
        return Db::one('SELECT * FROM ' . Db::LINKS . ' WHERE kind = ? AND local_id = ? AND ref = ? AND environment = ?', [$kind, $localId, $ref, $environment]);
    }

    /** @param array<string, mixed> $fields */
    public static function save(string $kind, int $localId, string $environment, array $fields, string $ref = ''): void
    {
        $allowed = ['remote_id', 'product_id', 'order_num', 'invoice_id', 'paid', 'remote_status', 'remote_next_due', 'last_sync', 'note'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        $existing = self::find($kind, $localId, $environment, $ref);
        $now = Db::now();
        if ($existing === null) {
            $cols = array_merge(['kind', 'local_id', 'ref', 'environment', 'created_at', 'updated_at'], array_keys($fields));
            $vals = array_merge([$kind, $localId, $ref, $environment, $now, $now], array_values($fields));
            Db::exec('INSERT INTO ' . Db::LINKS . ' (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', $vals);

            return;
        }
        if ($fields === []) {
            return;
        }
        $set = implode(', ', array_map(static fn (string $c): string => $c . ' = ?', array_keys($fields)));
        Db::exec('UPDATE ' . Db::LINKS . ' SET ' . $set . ', updated_at = ? WHERE id = ?', array_merge(array_values($fields), [$now, $existing['id']]));
    }

    public static function appendNote(string $kind, int $localId, string $environment, string $line): void
    {
        $existing = self::find($kind, $localId, $environment);
        $note = trim((string) ($existing['note'] ?? ''));
        $note = trim($note . "\n" . date('Y-m-d H:i') . ' ' . $line);
        // Keep the last 4 KB: the note is a recent-history aid, not an audit log (WHMCS has that).
        if (strlen($note) > 4096) {
            $note = substr($note, -4096);
        }
        self::save($kind, $localId, $environment, ['note' => $note]);
    }

    /** @return list<array<string, mixed>> */
    public static function linkedServices(string $environment, int $limit): array
    {
        return Db::all('SELECT * FROM ' . Db::LINKS . ' WHERE kind = ? AND environment = ? AND remote_id IS NOT NULL ORDER BY last_sync IS NOT NULL, last_sync ASC LIMIT ' . max(1, $limit), [self::SERVICE, $environment]);
    }
}
