<?php

require_once __DIR__ . '/../Core/Database.php';

/**
 * At most one confirmation mail per address per RESEND_AFTER_DAYS (28b), so the reminder
 * form can't be used to flood someone's inbox. Stores HMAC(email), never the address.
 */
final class ReminderConfirmation
{
    /** Same as ReminderConfirmMail::LINK_VALID_DAYS: a new link only once the old one has died. */
    public const RESEND_AFTER_DAYS = 7;
    private const HASH_ALGORITHM = 'sha256';
    private const PURPOSE = 'reminder-throttle';

    /** True if a mail may be sent now; the slot is taken atomically (INSERT IGNORE on the primary key). */
    public static function claimSendSlot(string $email, string $secretKey): bool
    {
        $pdo = Database::getConnection();
        // Lazy cleanup: an expired row would otherwise block the address forever
        $pdo->prepare('DELETE FROM reminder_confirm_sent WHERE sent_at < DATE_SUB(NOW(), INTERVAL ? DAY)')
            ->execute([self::RESEND_AFTER_DAYS]);

        $stmt = $pdo->prepare('INSERT IGNORE INTO reminder_confirm_sent (email_hmac) VALUES (?)');
        $stmt->execute([self::emailHmac($email, $secretKey)]);
        return $stmt->rowCount() === 1;
    }

    /** Frees the slot after a failed send, so the person can try again at once. */
    public static function releaseSendSlot(string $email, string $secretKey): void
    {
        Database::getConnection()->prepare('DELETE FROM reminder_confirm_sent WHERE email_hmac = ?')
            ->execute([self::emailHmac($email, $secretKey)]);
    }

    /** Keyed hash: a plain sha256 of an address can be reversed by hashing a list of known addresses. */
    private static function emailHmac(string $email, string $secretKey): string
    {
        return hash_hmac(self::HASH_ALGORITHM, self::PURPOSE . ':' . strtolower(trim($email)), $secretKey);
    }
}
