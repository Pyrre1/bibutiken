<?php

/**
 * Admin login failure counters, one per bucket (a known device, or all unknown devices together).
 * Fixed window: at most MAX_ATTEMPTS attempts per WINDOW_MINUTES; the count starts over when the window has passed.
 */
final class LoginThrottle
{
    public const MAX_ATTEMPTS = 5;
    public const WINDOW_MINUTES = 15;
    public const PRUNE_AFTER_HOURS = 24;
    public const UNKNOWN_DEVICES_BUCKET = 'unknown';
    private const DEVICE_BUCKET_PREFIX = 'device:';
    private const DEVICE_HASH_ALGORITHM = 'sha256';

    public static function deviceBucket(string $deviceId): string
    {
        // Hashed so the table holds nothing that could be put back into a cookie.
        return self::DEVICE_BUCKET_PREFIX . hash(self::DEVICE_HASH_ALGORITHM, $deviceId);
    }

    /**
     * Counts one attempt before the password is checked, in one atomic UPDATE, so parallel requests
     * cannot all pass on the same count (finding 44). False: the bucket is locked, nothing counted.
     * Both SET expressions read only window_started_at, which is assigned last, so the result does
     * not depend on MariaDB's left-to-right assignment.
     */
    public static function claim(string $bucket): bool
    {
        $pdo = Database::getConnection();
        $pdo->prepare('DELETE FROM admin_login_throttle WHERE window_started_at < NOW() - INTERVAL ? HOUR')
            ->execute([self::PRUNE_AFTER_HOURS]);
        $pdo->prepare('INSERT IGNORE INTO admin_login_throttle (bucket, window_started_at) VALUES (?, NOW())')
            ->execute([$bucket]);

        $stmt = $pdo->prepare(
            'UPDATE admin_login_throttle
             SET failed_attempts = IF(window_started_at > NOW() - INTERVAL :window1 MINUTE, failed_attempts + 1, 1),
                 window_started_at = IF(window_started_at > NOW() - INTERVAL :window2 MINUTE, window_started_at, NOW())
             WHERE bucket = :bucket
               AND (failed_attempts < :max OR window_started_at <= NOW() - INTERVAL :window3 MINUTE)'
        );
        $stmt->execute([
            'window1' => self::WINDOW_MINUTES,
            'window2' => self::WINDOW_MINUTES,
            'window3' => self::WINDOW_MINUTES,
            'bucket' => $bucket,
            'max' => self::MAX_ATTEMPTS,
        ]);
        // Always 1 when claimed: the count goes up, or the window restarts at a new NOW().
        return $stmt->rowCount() === 1;
    }

    public static function clear(string $bucket): void
    {
        Database::getConnection()
            ->prepare('DELETE FROM admin_login_throttle WHERE bucket = ?')
            ->execute([$bucket]);
    }
}
