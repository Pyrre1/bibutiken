<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Models/LoginLog.php';
require_once __DIR__ . '/../../app/Controllers/Admin/LoginController.php';

/**
 * Every admin login attempt is logged with time, username, IP and result, never the password.
 * Needs the local test database. Every test is rolled back.
 * Separate processes: a successful login regenerates the session ID, which needs a started session.
 */
#[RunTestsInSeparateProcesses]
final class LoginLogTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const TEST_USERNAME = 'login-log-test-user';
    private const TEST_PASSWORD = 'correct-horse-login-log-test';
    private const WRONG_PASSWORD = 'wrong-password-login-log-test';
    private const TEST_IP = '192.0.2.77'; // TEST-NET-1, never a real visitor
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
        $pdo->prepare('INSERT INTO admin_users (username, password_hash) VALUES (?, ?)')
            ->execute([self::TEST_USERNAME, password_hash(self::TEST_PASSWORD, PASSWORD_DEFAULT)]);
        $_SERVER['REMOTE_ADDR'] = self::TEST_IP;
    }

    protected function tearDown(): void
    {
        $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testSuccessfulLoginIsLogged(): void
    {
        Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD);

        self::assertSame(
            [['username' => self::TEST_USERNAME, 'ip' => self::TEST_IP, 'result' => LoginLog::RESULT_SUCCESS]],
            $this->loggedRows()
        );
    }

    public function testWrongPasswordIsLoggedWithoutThePassword(): void
    {
        Auth::attemptLogin(self::TEST_USERNAME, self::WRONG_PASSWORD);

        self::assertSame(
            [['username' => self::TEST_USERNAME, 'ip' => self::TEST_IP, 'result' => LoginLog::RESULT_WRONG_PASSWORD]],
            $this->loggedRows()
        );
        self::assertStringNotContainsString(self::WRONG_PASSWORD, $this->allLogText());
    }

    /** The "username" may be a password typed in the wrong field, so it is not stored. */
    public function testUnknownUsernameIsNotStored(): void
    {
        Auth::attemptLogin(self::WRONG_PASSWORD, self::WRONG_PASSWORD);

        self::assertSame(
            [['username' => null, 'ip' => self::TEST_IP, 'result' => LoginLog::RESULT_UNKNOWN_USER]],
            $this->loggedRows()
        );
        self::assertStringNotContainsString(self::WRONG_PASSWORD, $this->allLogText());
    }

    public function testAttemptOnLockedAccountIsLogged(): void
    {
        Database::getConnection()
            ->prepare('UPDATE admin_users SET locked_until = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE username = ?')
            ->execute([self::TEST_USERNAME]);

        Auth::attemptLogin(self::TEST_USERNAME, self::TEST_PASSWORD);

        self::assertSame(LoginLog::RESULT_LOCKED, $this->loggedRows()[0]['result']);
    }

    public function testInvalidCsrfIsLoggedWithoutUsernameOrPassword(): void
    {
        $_SESSION['csrf_token'] = self::CSRF_TOKEN;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['csrf_token' => 'wrong', 'username' => self::TEST_USERNAME, 'password' => self::WRONG_PASSWORD];

        ob_start();
        LoginController::index();
        ob_end_clean();

        self::assertSame(
            [['username' => null, 'ip' => self::TEST_IP, 'result' => LoginLog::RESULT_CSRF]],
            $this->loggedRows()
        );
        self::assertStringNotContainsString(self::WRONG_PASSWORD, $this->allLogText());
    }

    public function testRowsOlderThanRetentionAreDeletedOnInsert(): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare(
            "INSERT INTO admin_login_log (attempted_at, ip, result)
             VALUES (DATE_SUB(NOW(), INTERVAL ? DAY), ?, 'success')"
        )->execute([LoginLog::RETENTION_DAYS + 1, self::TEST_IP]);

        LoginLog::record(null, LoginLog::RESULT_UNKNOWN_USER);

        self::assertCount(1, $this->loggedRows());
    }

    public function testForwardedForCombinesProxyHeaders(): void
    {
        $server = ['HTTP_X_FORWARDED_FOR' => '203.0.113.5, 10.0.0.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.5'];

        self::assertSame(
            'X-Forwarded-For: 203.0.113.5, 10.0.0.1; CF-Connecting-IP: 203.0.113.5',
            LoginLog::forwardedFor($server)
        );
    }

    public function testForwardedForIsNullWithoutProxyHeaders(): void
    {
        self::assertNull(LoginLog::forwardedFor(['REMOTE_ADDR' => self::TEST_IP]));
    }

    /** @return list<array{username: ?string, ip: string, result: string}> */
    private function loggedRows(): array
    {
        return Database::getConnection()
            ->query('SELECT username, ip, result FROM admin_login_log ORDER BY id')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    private function allLogText(): string
    {
        $rows = Database::getConnection()->query('SELECT * FROM admin_login_log')->fetchAll(PDO::FETCH_ASSOC);
        return json_encode($rows, JSON_THROW_ON_ERROR);
    }
}
