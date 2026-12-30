<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/AdminDeviceCookie.php';
require_once __DIR__ . '/../../app/Models/LoginLog.php';
require_once __DIR__ . '/../../app/Models/LoginThrottle.php';
require_once __DIR__ . '/../../app/Controllers/Admin/LoginController.php';

/**
 * Finding 43: a device that has logged in before keeps its own failure counter, so nobody can lock
 * the owner out by guessing; all unknown devices share one counter.
 * Needs the local test database. Every test is rolled back.
 * Separate processes: a successful login regenerates the session ID and sets a cookie.
 */
#[RunTestsInSeparateProcesses]
final class LoginThrottleTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const TEST_USERNAME = 'login-throttle-test-user';
    private const TEST_PASSWORD = 'correct-horse-login-throttle-test';
    private const WRONG_PASSWORD = 'wrong-password-login-throttle-test';
    private const CSRF_TOKEN = 'test-csrf-token';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        session_start();
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM admin_login_log');
        $pdo->exec('DELETE FROM admin_login_throttle');
        $pdo->prepare('INSERT INTO admin_users (username, password_hash) VALUES (?, ?)')
            ->execute([self::TEST_USERNAME, password_hash(self::TEST_PASSWORD, PASSWORD_DEFAULT)]);
        $_SERVER['REMOTE_ADDR'] = '192.0.2.78'; // TEST-NET-1, never a real visitor
    }

    protected function tearDown(): void
    {
        $_POST = $_SESSION = $_COOKIE = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testUnknownDevicesAreLockedAfterMaxFailures(): void
    {
        $this->failLogins(LoginThrottle::MAX_ATTEMPTS);

        $result = Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD);

        self::assertFalse($result['success']);
        self::assertSame(Auth::LOCKED_MESSAGE, $result['message']);
        self::assertArrayNotHasKey('admin_id', $_SESSION);
    }

    public function testLockedAttemptWritesNoLogRow(): void
    {
        $this->failLogins(LoginThrottle::MAX_ATTEMPTS);

        Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD);

        self::assertSame(LoginThrottle::MAX_ATTEMPTS, $this->logRowCount());
    }

    public function testUnknownUsernameCountsAsFailure(): void
    {
        for ($i = 0; $i < LoginThrottle::MAX_ATTEMPTS; $i++) {
            Auth::attemptLogin('no-such-user', self::WRONG_PASSWORD);
        }

        self::assertFalse(Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD)['success']);
    }

    public function testInvalidCsrfCountsAsFailure(): void
    {
        $_SESSION['csrf_token'] = self::CSRF_TOKEN;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['csrf_token' => 'wrong', 'username' => self::TEST_USERNAME, 'password' => self::TEST_PASSWORD];
        for ($i = 0; $i <= LoginThrottle::MAX_ATTEMPTS; $i++) {
            ob_start();
            LoginController::index();
            $page = ob_get_clean();
        }

        self::assertStringContainsString(Security::e(Auth::LOCKED_MESSAGE), $page);
        self::assertSame(LoginThrottle::MAX_ATTEMPTS, $this->logRowCount());
    }

    public function testKnownDeviceLogsInWhileUnknownDevicesAreLocked(): void
    {
        $this->failLogins(LoginThrottle::MAX_ATTEMPTS);
        $_COOKIE[AdminDeviceCookie::NAME] = AdminDeviceCookie::create($this->secretKey());

        self::assertTrue(Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD)['success']);
    }

    public function testKnownDeviceHasItsOwnLock(): void
    {
        $_COOKIE[AdminDeviceCookie::NAME] = AdminDeviceCookie::create($this->secretKey());
        $this->failLogins(LoginThrottle::MAX_ATTEMPTS);

        self::assertFalse(Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD)['success']);

        $_COOKIE = [];
        self::assertTrue(Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD)['success']);
    }

    public function testForgedDeviceCookieCountsAsUnknownDevice(): void
    {
        $this->failLogins(LoginThrottle::MAX_ATTEMPTS);
        [$deviceId] = explode('.', AdminDeviceCookie::create($this->secretKey()));
        $_COOKIE[AdminDeviceCookie::NAME] = $deviceId . '.' . str_repeat('0', 64);

        self::assertFalse(Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD)['success']);
    }

    public function testArrayDeviceCookieCountsAsUnknownDevice(): void
    {
        $_COOKIE[AdminDeviceCookie::NAME] = ['x'];

        self::assertNull(AdminDeviceCookie::deviceId($_COOKIE[AdminDeviceCookie::NAME], $this->secretKey()));
    }

    /** Before 43 the count stayed at the limit after a lock, so each later wrong try re-locked at once. */
    public function testCountStartsOverWhenTheWindowHasPassed(): void
    {
        $this->failLogins(LoginThrottle::MAX_ATTEMPTS);
        Database::getConnection()->prepare(
            'UPDATE admin_login_throttle SET window_started_at = NOW() - INTERVAL ? MINUTE'
        )->execute([LoginThrottle::WINDOW_MINUTES + 1]);

        $this->failLogins(LoginThrottle::MAX_ATTEMPTS - 1);

        self::assertTrue(Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD)['success']);
    }

    public function testSuccessClearsTheCount(): void
    {
        $this->failLogins(LoginThrottle::MAX_ATTEMPTS - 1);
        Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD);
        $this->failLogins(LoginThrottle::MAX_ATTEMPTS - 1);

        self::assertTrue(Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD)['success']);
    }

    public function testOldBucketsArePruned(): void
    {
        Database::getConnection()->prepare(
            "INSERT INTO admin_login_throttle (bucket, failed_attempts, window_started_at)
             VALUES ('device:old', 1, NOW() - INTERVAL ? HOUR)"
        )->execute([LoginThrottle::PRUNE_AFTER_HOURS + 1]);

        Auth::attemptLogin(self::TEST_USERNAME, self::WRONG_PASSWORD);

        $buckets = Database::getConnection()->query('SELECT bucket FROM admin_login_throttle')->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame([LoginThrottle::UNKNOWN_DEVICES_BUCKET], $buckets);
    }

    private function failLogins(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            self::assertFalse(Auth::attemptLogin(self::TEST_USERNAME, self::WRONG_PASSWORD)['success']);
        }
    }

    private function logRowCount(): int
    {
        return (int) Database::getConnection()->query('SELECT COUNT(*) FROM admin_login_log')->fetchColumn();
    }

    private function secretKey(): string
    {
        $config = require __DIR__ . '/../../config/config.php';
        return $config['mail']['secret_key'];
    }
}
