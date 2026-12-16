<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Settings.php';

/**
 * Reminder sign-up on the closed winter feed page.
 * Needs the local test database. Every test is rolled back.
 * Separate processes: the header includes _banners.php with require_once (once per process).
 */
#[RunTestsInSeparateProcesses]
final class ReminderSignupTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_IP = '192.0.2.99'; // TEST-NET-1, never a real visitor
    private const FIRST_EMAIL = 'reminder-test-1@example.invalid';
    private const SECOND_EMAIL = 'reminder-test-2@example.invalid';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        Settings::set('preorder_enabled', '0');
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

    /** A forged cross-site POST must not add the address to the mailing list. */
    public function testSignupWithoutValidCsrfCreatesNoCustomer(): void
    {
        $page = $this->signUp(self::FIRST_EMAIL, 'wrong');

        self::assertStringContainsString('Ogiltig begäran', $page);
        self::assertSame(0, $this->countCustomers(self::FIRST_EMAIL));
    }

    public function testSignupWithValidCsrfCreatesCustomer(): void
    {
        $page = $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);

        self::assertStringContainsString('Du kommer få ett mejl', $page);
        self::assertSame(1, $this->countCustomers(self::FIRST_EMAIL));
    }

    /** A script must not fill the customer list from one IP. */
    public function testSecondSignupFromSameIpWithinHourIsRejected(): void
    {
        $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);
        $page = $this->signUp(self::SECOND_EMAIL, self::CSRF_TOKEN);

        self::assertStringContainsString('Du har redan skrivit upp dig nyligen', $page);
        self::assertSame(0, $this->countCustomers(self::SECOND_EMAIL));
    }

    public function testInvalidInputDoesNotUseUpRateLimit(): void
    {
        $this->signUp('not-an-email', self::CSRF_TOKEN);
        $page = $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);

        self::assertStringContainsString('Du kommer få ett mejl', $page);
    }

    private function signUp(string $email, string $csrfToken): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'reminder_submit' => '',
            'reminder_name'   => 'Test Testsson',
            'reminder_email'  => $email,
            'csrf_token'      => $csrfToken,
        ];
        ob_start();
        PreOrderController::index();
        return (string) ob_get_clean();
    }

    private function countCustomers(string $email): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM customers WHERE email = ?');
        $stmt->execute([$email]);
        return (int) $stmt->fetchColumn();
    }
}
