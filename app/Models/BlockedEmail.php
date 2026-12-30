<?php

require_once __DIR__ . '/../Core/Database.php';

/**
 * Addresses the owner has blocked on request (141): never mailed, refused by every sign-up and
 * the order form. Stores HMAC(email), never the address, so the list itself holds no address.
 */
final class BlockedEmail
{
    public const REASON_MAX_LENGTH = 255;
    private const HASH_ALGORITHM = 'sha256';
    private const PURPOSE = 'blocked-email';

    /** False if the address was already blocked. */
    public static function add(string $email, string $reason): bool
    {
        $stmt = Database::getConnection()->prepare('INSERT IGNORE INTO blocked_emails (email_hmac, reason) VALUES (?, ?)');
        $stmt->execute([self::emailHmac($email), $reason]);
        return $stmt->rowCount() === 1;
    }

    /** Removes the row only if the retyped address is the one blocked in it, so the wrong row can't be lifted. */
    public static function removeIfAddressMatches(int $id, string $email): bool
    {
        $stmt = Database::getConnection()->prepare('DELETE FROM blocked_emails WHERE id = ? AND email_hmac = ?');
        $stmt->execute([$id, self::emailHmac($email)]);
        return $stmt->rowCount() === 1;
    }

    public static function isBlocked(string $email): bool
    {
        return self::findByEmail($email) !== null;
    }

    /** @return array{id: int, reason: string, created_at: string}|null */
    public static function findByEmail(string $email): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT id, reason, created_at FROM blocked_emails WHERE email_hmac = ?');
        $stmt->execute([self::emailHmac($email)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : ['id' => (int) $row['id'], 'reason' => $row['reason'], 'created_at' => $row['created_at']];
    }

    /** @return list<array{id: int, reason: string, created_at: string}> newest first */
    public static function all(): array
    {
        $rows = Database::getConnection()->query('SELECT id, reason, created_at FROM blocked_emails ORDER BY created_at DESC, id DESC')
            ->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn(array $row) => ['id' => (int) $row['id'], 'reason' => $row['reason'], 'created_at' => $row['created_at']], $rows);
    }

    /** Keyed hash: a plain sha256 of an address can be reversed by hashing a list of known addresses. */
    private static function emailHmac(string $email): string
    {
        $config = require __DIR__ . '/../../config/config.php';
        return hash_hmac(self::HASH_ALGORITHM, self::PURPOSE . ':' . strtolower(trim($email)), $config['mail']['secret_key']);
    }
}
