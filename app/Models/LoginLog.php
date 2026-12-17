<?php

class LoginLog
{
    public const RESULT_SUCCESS = 'success';
    public const RESULT_WRONG_PASSWORD = 'wrong_password';
    public const RESULT_LOCKED = 'locked';
    public const RESULT_UNKNOWN_USER = 'unknown_user';
    public const RESULT_CSRF = 'csrf';

    // GDPR: IPs are personal data, kept only as long as useful for spotting attacks.
    public const RETENTION_DAYS = 90;

    // Proxy headers, logged raw so we can see which one carries the client IP on one.com (finding 10).
    private const FORWARDED_HEADERS = [
        'X-Forwarded-For'  => 'HTTP_X_FORWARDED_FOR',
        'X-Real-IP'        => 'HTTP_X_REAL_IP',
        'CF-Connecting-IP' => 'HTTP_CF_CONNECTING_IP',
    ];
    private const FORWARDED_MAX_LENGTH = 255;
    private const IP_MAX_LENGTH = 45;

    public static function record(?string $username, string $result): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare('DELETE FROM admin_login_log WHERE attempted_at < DATE_SUB(NOW(), INTERVAL ? DAY)')
            ->execute([self::RETENTION_DAYS]);
        $pdo->prepare('INSERT INTO admin_login_log (username, ip, forwarded_for, result) VALUES (?, ?, ?, ?)')
            ->execute([
                $username,
                substr($_SERVER['REMOTE_ADDR'] ?? '', 0, self::IP_MAX_LENGTH),
                self::forwardedFor($_SERVER),
                $result,
            ]);
    }

    /** @param array<string, mixed> $server */
    public static function forwardedFor(array $server): ?string
    {
        $parts = [];
        foreach (self::FORWARDED_HEADERS as $headerName => $serverKey) {
            if (isset($server[$serverKey]) && $server[$serverKey] !== '') {
                $parts[] = $headerName . ': ' . $server[$serverKey];
            }
        }
        if ($parts === []) {
            return null;
        }
        return mb_substr(implode('; ', $parts), 0, self::FORWARDED_MAX_LENGTH);
    }
}
