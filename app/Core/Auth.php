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

        if (!self::claimAttempt($pdo, (int) $user['id'])) {
            LoginLog::record($user['username'], LoginLog::RESULT_LOCKED);
            return ['success' => false, 'message' => 'Kontot är temporärt låst. Försök igen senare.'];
        }

        if (!password_verify($password, $user['password_hash'])) {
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

    /**
     * Counts the attempt as failed before the password is checked, in one atomic UPDATE, so parallel
     * requests cannot all pass the lock check on the same count (finding 44). A success resets it.
     * locked_until is set before failed_attempts so both read the old value, whatever the SQL mode.
     */
    private static function claimAttempt(PDO $pdo, int $userId): bool
    {
        $stmt = $pdo->prepare(
            'UPDATE admin_users
             SET locked_until = IF(failed_attempts + 1 >= ?, NOW() + INTERVAL ? MINUTE, NULL),
                 failed_attempts = failed_attempts + 1
             WHERE id = ? AND (locked_until IS NULL OR locked_until <= NOW())'
        );
        $stmt->execute([self::MAX_ATTEMPTS, self::LOCKOUT_MINUTES, $userId]);
        return $stmt->rowCount() === 1;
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