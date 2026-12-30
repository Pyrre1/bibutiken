<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/AdminDeviceCookie.php';
require_once __DIR__ . '/../Models/LoginLog.php';
require_once __DIR__ . '/../Models/LoginThrottle.php';

class Auth
{
    public const LOCKED_MESSAGE = 'För många försök. Försök igen om ' . LoginThrottle::WINDOW_MINUTES . ' minuter.';
    private const INVALID_CSRF_MESSAGE = 'Ogiltig begäran, försök igen.';

    public static function attemptLogin(string $username, string $password): array
    {
        $secretKey = self::secretKey();
        $bucket = self::throttleBucket($secretKey);
        // A locked attempt is not logged, so scripted guessing cannot grow admin_login_log.
        if (!LoginThrottle::claim($bucket)) {
            return ['success' => false, 'message' => self::LOCKED_MESSAGE];
        }

        $pdo = Database::getConnection();

        $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE username = ?');
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if (!$user) {
            LoginLog::record(null, LoginLog::RESULT_UNKNOWN_USER);
            return ['success' => false, 'message' => 'Fel användarnamn eller lösenord.'];
        }

        if (!password_verify($password, $user['password_hash'])) {
            LoginLog::record($user['username'], LoginLog::RESULT_WRONG_PASSWORD);
            return ['success' => false, 'message' => 'Fel användarnamn eller lösenord.'];
        }

        LoginThrottle::clear($bucket);
        LoginLog::record($user['username'], LoginLog::RESULT_SUCCESS);
        AdminDeviceCookie::send($secretKey);

        session_regenerate_id(true);
        $_SESSION['admin_id'] = $user['id'];
        $_SESSION['admin_username'] = $user['username'];

        // Record last login for dashboard "new orders since last login"
        $now = date('Y-m-d H:i:s');
        $_SESSION['previous_login_at'] = $user['last_login_at']; // store BEFORE updating
        $pdo->prepare('UPDATE admin_users SET last_login_at = ? WHERE id = ?')
            ->execute([$now, $user['id']]);

        return ['success' => true];
    }

    /** Counts a failed CSRF check like a wrong password. Returns the error to show. */
    public static function rejectInvalidCsrf(): string
    {
        if (!LoginThrottle::claim(self::throttleBucket(self::secretKey()))) {
            return self::LOCKED_MESSAGE;
        }
        // Username unchecked here, so not logged: it may be a password typed in the wrong field.
        LoginLog::record(null, LoginLog::RESULT_CSRF);
        return self::INVALID_CSRF_MESSAGE;
    }

    /** A browser that logged in before has its own counter; every other attempt shares one (finding 43). */
    private static function throttleBucket(string $secretKey): string
    {
        $deviceId = AdminDeviceCookie::deviceId($_COOKIE[AdminDeviceCookie::NAME] ?? null, $secretKey);
        return $deviceId === null ? LoginThrottle::UNKNOWN_DEVICES_BUCKET : LoginThrottle::deviceBucket($deviceId);
    }

    private static function secretKey(): string
    {
        $config = require __DIR__ . '/../../config/config.php';
        return $config['mail']['secret_key'];
    }

    public static function isLoggedIn(): bool
    {
        return !empty($_SESSION['admin_id']);
    }

    public static function requireLogin(): void
    {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');

        if (!self::isLoggedIn()) {
            header('Location: /admin/login');
            exit;
        }
    }

    public static function logout(): void
    {
        $_SESSION = [];
        session_destroy();
    }
}