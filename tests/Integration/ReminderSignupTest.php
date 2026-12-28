<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MailpitClient.php';
require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Settings.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';

/**
 * Reminder sign-up on the closed winter feed page. Double opt-in (28b): the form only
 * sends a confirmation link; the customer is added when the link is confirmed.
 * Needs the bibdev stack. Every test is rolled back, Mailpit messages deleted.
 * Separate processes: the header includes _banners.php with require_once (once per process).
 */
#[RunTestsInSeparateProcesses]
final class ReminderSignupTest extends TestCase
{
    use MailpitClient;

    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const SUCCESS_TEXT = 'klicka på länken i mejlet';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_IP = '192.0.2.99'; // TEST-NET-1, never a real visitor
    private const FIRST_EMAIL = 'reminder-test-first@example.invalid';
    private const EMAIL_PATTERN = 'reminder-test-%d@example.invalid';
    private const SESSION_KEY_FORM_SHOWN_AT = 'preorder_form_shown_at';
    private const SECONDS_SINCE_FORM_SHOWN = 60;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE || getenv('MAIL_SMTP_HOST') !== self::MAILPIT_HOST) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE . ' and MAIL_SMTP_HOST=' . self::MAILPIT_HOST);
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
            $this->deleteMessagesTo(self::FIRST_EMAIL);
            for ($i = 1; $i <= PreOrder::SUBMITS_PER_IP_PER_HOUR + 1; $i++) {
                $this->deleteMessagesTo(sprintf(self::EMAIL_PATTERN, $i));
            }
        }
    }

    /** A forged cross-site POST must not add the address to the mailing list. */
    public function testSignupWithoutValidCsrfCreatesNoCustomer(): void
    {
        $page = $this->signUp(self::FIRST_EMAIL, 'wrong');

        self::assertStringContainsString('Ogiltig begäran', $page);
        self::assertSame(0, $this->countCustomers(self::FIRST_EMAIL));
    }

    /** Anyone can type any address: nothing is stored until the inbox owner confirms. */
    public function testSignupSendsConfirmationAndCreatesNoCustomer(): void
    {
        $page = $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);

        self::assertStringContainsString(self::SUCCESS_TEXT, $page);
        self::assertSame(0, $this->countCustomers(self::FIRST_EMAIL));
        self::assertSame(1, $this->countMailLog(self::FIRST_EMAIL));
        self::assertStringContainsString('/paminnelse/bekrafta?', $this->messageText($this->messagesTo(self::FIRST_EMAIL)[0]['ID']));
    }

    /** Repeated sign-ups of someone else's address must not flood that inbox. Same page: no hint. */
    public function testSecondSignupWithinResendWindowSendsNoMail(): void
    {
        $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);

        $page = $this->signUp(' ' . strtoupper(self::FIRST_EMAIL), self::CSRF_TOKEN);

        self::assertStringContainsString(self::SUCCESS_TEXT, $page);
        self::assertSame(1, $this->countMailLog(self::FIRST_EMAIL));
    }

    /** The throttle row is all that is stored: HMAC(email), never the address itself. */
    public function testThrottleStoresNoPlainAddress(): void
    {
        $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);

        $stmt = Database::getConnection()->query('SELECT email_hmac FROM reminder_confirm_sent');
        $stored = $stmt->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotContains(self::FIRST_EMAIL, $stored);
        self::assertNotContains(hash('sha256', self::FIRST_EMAIL), $stored);
        self::assertNotEmpty($stored);
    }

    /** A shared IP (mobile network, household) gets several sign-ups; a script filling the list does not. */
    public function testSignupOverHourlyLimitFromSameIpIsRejected(): void
    {
        for ($i = 1; $i <= PreOrder::SUBMITS_PER_IP_PER_HOUR; $i++) {
            $page = $this->signUp(sprintf(self::EMAIL_PATTERN, $i), self::CSRF_TOKEN);
            self::assertStringContainsString(self::SUCCESS_TEXT, $page, "sign-up $i");
        }

        $overLimitEmail = sprintf(self::EMAIL_PATTERN, PreOrder::SUBMITS_PER_IP_PER_HOUR + 1);
        $page = $this->signUp($overLimitEmail, self::CSRF_TOKEN);

        self::assertStringContainsString('från ditt nätverk', $page);
        self::assertStringContainsString(Security::e(SiteEmails::contact()), $page);
        self::assertSame(0, $this->countMailLog($overLimitEmail));
    }

    public function testInvalidInputDoesNotUseUpRateLimit(): void
    {
        for ($i = 1; $i <= PreOrder::SUBMITS_PER_IP_PER_HOUR; $i++) {
            $this->signUp('not-an-email', self::CSRF_TOKEN);
        }
        $page = $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN);

        self::assertStringContainsString(self::SUCCESS_TEXT, $page);
    }

    /** The bot sees the normal success text, so it learns nothing about the trap. */
    public function testFilledHoneypotFakesSuccessAndCreatesNoCustomer(): void
    {
        $page = $this->signUp(self::FIRST_EMAIL, self::CSRF_TOKEN, ['website' => 'https://spam.invalid']);

        self::assertStringContainsString(self::SUCCESS_TEXT, $page);
        self::assertSame(0, $this->countCustomers(self::FIRST_EMAIL));
        self::assertSame(0, $this->countMailLog(self::FIRST_EMAIL));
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

    private function countMailLog(string $email): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM mail_log WHERE recipient = ?');
        $stmt->execute([$email]);
        return (int) $stmt->fetchColumn();
    }

    private function countCustomers(string $email): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM customers WHERE email = ?');
        $stmt->execute([$email]);
        return (int) $stmt->fetchColumn();
    }
}
