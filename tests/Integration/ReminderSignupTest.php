<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Settings.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';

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
    private const FIRST_EMAIL = 'reminder-test-first@example.invalid';
    private const EMAIL_PATTERN = 'reminder-test-%d@example.invalid';
    private const SESSION_KEY_FORM_SHOWN_AT = 'preorder_form_shown_at';
    private const SECONDS_SINCE_FORM_SHOWN = 60;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        Settings::set('preorder_enabled', '0');
        $_SESSION = [
            'csrf_token'                    => self::CSRF_TOKEN,
            self::SESSION_KEY_FORM_SHOWN_AT => time() - self::SECONDS_SINCE_FORM_SHOWN,
        ];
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

    /** A shared IP (mobile network, household) gets several sign-ups; a script filling the list does not. */
    public function testSignupOverHourlyLimitFromSameIpIsRejected(): void
    {
        for ($i = 1; $i <= PreOrder::SUBMITS_PER_IP_PER_HOUR; $i++) {
            $page = $this->signUp(sprintf(self::EMAIL_PATTERN, $i), self::CSRF_TOKEN);
            self::assertStringContainsString('Du kommer få ett mejl', $page, "sign-up $i");
        }

        $overLimitEmail = sprintf(self::EMAIL_PATTERN, PreOrder::SUBMITS_PER_IP_PER_HOUR + 1);
        $page = $this->signUp($overLimitEmail, self::CSRF_TOKEN);

        self::assertStringContainsString('från ditt nätverk', $page);
        self::assertStringContainsString(Security::e(SiteEmails::contact()), $page);
        self::assertSame(0, $this->countCustomers($overLimitEmail));
    }

    public function testInvalidInputDoesNotUseUpRateLimit(): void
    {
        for ($i = 1; $i <= PreOrder::SUBMITS_PER_IP_PER_HOUR; $i++) {
            $this->signUp('not-an-email', self::CSRF_TOKEN);
        }
        $page = $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);

        self::assertStringContainsString('Du kommer få ett mejl', $page);
    }

    /** The bot sees the normal success text, so it learns nothing about the trap. */
    public function testFilledHoneypotFakesSuccessAndCreatesNoCustomer(): void
    {
        $page = $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN, ['website' => 'https://spam.invalid']);

        self::assertStringContainsString('Du kommer få ett mejl', $page);
        self::assertSame(0, $this->countCustomers(self::FIRST_EMAIL));
    }

    public function testSignupRightAfterPageLoadIsRejected(): void
    {
        $_SESSION[self::SESSION_KEY_FORM_SHOWN_AT] = time();

        $page = $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);

        self::assertStringContainsString('för snabbt', $page);
        self::assertSame(0, $this->countCustomers(self::FIRST_EMAIL));
    }

    /** A bot posting straight to the URL never loaded the page, so no time is recorded. */
    public function testSignupWithoutPageLoadIsRejected(): void
    {
        unset($_SESSION[self::SESSION_KEY_FORM_SHOWN_AT]);

        $page = $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);

        self::assertStringContainsString('för snabbt', $page);
        self::assertSame(0, $this->countCustomers(self::FIRST_EMAIL));
    }

    /** @param array<string, string> $extraFields */
    private function signUp(string $email, string $csrfToken, array $extraFields = []): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $extraFields + [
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
