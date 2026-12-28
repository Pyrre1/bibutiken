<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Models/LoginLog.php';
require_once __DIR__ . '/../../app/Controllers/Admin/LoginController.php';

/**
 * Tampered field types on the login form (53): an array went into Auth::attemptLogin(string)
 * → TypeError (500). Needs the local test database (rolled back), separate processes as LoginLogTest.
 */
#[RunTestsInSeparateProcesses]
final class LoginInputTypeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_IP = '192.0.2.78'; // TEST-NET-1, never a real visitor

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        session_start();
        Database::getConnection()->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN];
        $_SERVER['REMOTE_ADDR'] = self::TEST_IP;
    }

    protected function tearDown(): void
    {
        $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function tamperedFields(): array
    {
        return [
            'username as array' => [['username' => ['dev'], 'password' => 'x']],
            'password as array' => [['username' => 'dev', 'password' => ['x']]],
        ];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('tamperedFields')]
    public function testTamperedFieldIsBadRequest(array $fields): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $fields + ['csrf_token' => self::CSRF_TOKEN];

        $this->expectException(BadRequestException::class);
        ob_start();
        try {
            LoginController::index();
        } finally {
            ob_end_clean();
        }
    }
}
