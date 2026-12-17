<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/../Models/LoginLog.php';

class Auth
{
    private const MAX_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 15;

    public static function attemptLogin(string $username, string $password): array
    {
        $pdo = Database::getConnection();

        $stmt = $pdo->prepare('SELECT * FROM admin_users WHERE username = ?');
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        if (!$user) {
            LoginLog::record(null, LoginLog::RESULT_UNKNOWN_USER);
            return ['success' => false, 'message' => 'Fel användarnamn eller lösenord.'];
        }

        if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
            LoginLog::record($user['username'], LoginLog::RESULT_LOCKED);
            return ['success' => false, 'message' => 'Kontot är temporärt låst. Försök igen senare.'];
        }

        if (!password_verify($password, $user['password_hash'])) {
            self::registerFailedAttempt($pdo, $user);
            LoginLog::record($user['username'], LoginLog::RESULT_WRONG_PASSWORD);
            return ['success' => false, 'message' => 'Fel användarnamn eller lösenord.'];
        }

        $stmt = $pdo->prepare('UPDATE admin_users SET failed_attempts = 0, locked_until = NULL WHERE id = ?');
        $stmt->execute([$user['id']]);

        LoginLog::record($user['username'], LoginLog::RESULT_SUCCESS);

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

    private static function registerFailedAttempt(PDO $pdo, array $user): void
    {
        $attempts = $user['failed_attempts'] + 1;
        $lockedUntil = null;

        if ($attempts >= self::MAX_ATTEMPTS) {
            $lockedUntil = date('Y-m-d H:i:s', time() + self::LOCKOUT_MINUTES * 60);
        }

        $stmt = $pdo->prepare('UPDATE admin_users SET failed_attempts = ?, locked_until = ? WHERE id = ?');
        $stmt->execute([$attempts, $lockedUntil, $user['id']]);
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