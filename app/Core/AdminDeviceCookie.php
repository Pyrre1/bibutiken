<?php

/**
 * Signed cookie that marks a browser where the admin has logged in before (finding 43, OWASP
 * "device cookies"). Such a device gets its own login failure counter, so guessing from elsewhere
 * cannot lock the owner out. Only ever set after a successful admin login and only sent to /admin,
 * so customers never get it. Value: "<random id>.<HMAC of the id>".
 * The "admin-device:" prefix keeps this signature apart from others made with the same key.
 */
final class AdminDeviceCookie
{
    public const NAME = 'admin_device';
    private const PATH = '/admin';
    private const LIFETIME_DAYS = 365;
    private const SECONDS_PER_DAY = 86400;
    private const ID_BYTES = 16;
    private const HASH_ALGORITHM = 'sha256';
    private const PURPOSE = 'admin-device';
    private const VALUE_PATTERN = '/^([0-9a-f]{32})\.([0-9a-f]{64})$/';

    public static function create(string $secretKey): string
    {
        $deviceId = bin2hex(random_bytes(self::ID_BYTES));
        return $deviceId . '.' . self::sign($deviceId, $secretKey);
    }

    /** The device id if the cookie is ours and untampered, else null. */
    public static function deviceId(mixed $cookieValue, string $secretKey): ?string
    {
        if (!is_string($cookieValue) || !preg_match(self::VALUE_PATTERN, $cookieValue, $match)) {
            return null;
        }
        // hash_equals: constant-time compare, so response timing leaks nothing about the signature
        return hash_equals(self::sign($match[1], $secretKey), $match[2]) ? $match[1] : null;
    }

    public static function send(string $secretKey): void
    {
        setcookie(self::NAME, self::create($secretKey), [
            'expires' => time() + self::LIFETIME_DAYS * self::SECONDS_PER_DAY,
            'path' => self::PATH,
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    private static function sign(string $deviceId, string $secretKey): string
    {
        return hash_hmac(self::HASH_ALGORITHM, self::PURPOSE . ':' . $deviceId, $secretKey);
    }
}
