<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/CustomerInput.php';
require_once __DIR__ . '/../../app/Models/Settings.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';

/**
 * Name and email limits on the public order and reminder forms (31, 78), and the
 * confirmation mail's greeting. Needs the bibdev stack. DB rows are rolled back,
 * Mailpit messages deleted.
 * Separate processes: the header includes _banners.php with require_once (once per process).
 */
#[RunTestsInSeparateProcesses]
final class PreOrderCustomerInputTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const MAILPIT_API_PORT = 8025;
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_IP = '192.0.2.97'; // TEST-NET-1, never a real visitor
    private const EMAIL = 'customer-input-test@example.invalid';
    private const STORED_NAME = 'Stored Name';
    private const TYPED_NAME = 'Typed By Anyone';
    private const SESSION_KEY_FORM_SHOWN_AT = 'preorder_form_shown_at';
    private const SECONDS_SINCE_FORM_SHOWN = 60;
    private const PRODUCT_PRICE_ORE = 10000;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE || getenv('MAIL_SMTP_HOST') !== self::MAILPIT_HOST) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE . ' and MAIL_SMTP_HOST=' . self::MAILPIT_HOST);
        }
        Database::getConnection()->beginTransaction();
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

    /** Over the column size this was a PDOException (500) after the rate-limit row was written. */
    public function testOrderWithOverlongNameShowsErrorAndUsesNoAttempt(): void
    {
        Settings::set('preorder_enabled', '1');
        $attemptsBefore = $this->countAttempts();

        $page = $this->postOrder(str_repeat('a', 300));

        self::assertStringContainsString('högst ' . CustomerInput::NAME_MAX_LENGTH . ' tecken', $page);
        self::assertSame($attemptsBefore, $this->countAttempts());
        self::assertSame(0, $this->countCustomers());
    }

    /** A line break in a stored name broke the admin confirm() dialog (78). */
    public function testOrderWithLineBreakInNameIsRejected(): void
    {
        Settings::set('preorder_enabled', '1');

        $page = $this->postOrder("Anna\nAndersson");

        self::assertStringContainsString('otillåtna tecken', $page);
        self::assertSame(0, $this->countCustomers());
    }

    public function testReminderWithOverlongNameIsRejected(): void
    {
        Settings::set('preorder_enabled', '0');
        $attemptsBefore = $this->countAttempts();

        $page = $this->post([
            'reminder_submit' => '1',
            'reminder_name'   => str_repeat('a', CustomerInput::NAME_MAX_LENGTH + 1),
            'reminder_email'  => self::EMAIL,
        ]);

        self::assertStringContainsString('högst ' . CustomerInput::NAME_MAX_LENGTH . ' tecken', $page);
        self::assertSame($attemptsBefore, $this->countAttempts());
        self::assertSame(0, $this->countCustomers());
    }

    public function testFormsCapInputLength(): void
    {
        foreach (['1', '0'] as $preorderEnabled) {
            Settings::set('preorder_enabled', $preorderEnabled);
            $page = $this->get();

            self::assertStringContainsString('maxlength="' . CustomerInput::NAME_MAX_LENGTH . '"', $page);
            self::assertStringContainsString('maxlength="' . CustomerInput::EMAIL_MAX_LENGTH . '"', $page);
        }
    }

    /** The typed name went into a mail to the address owner's inbox, whatever it said. */
    public function testConfirmationGreetsWithStoredName(): void
    {
        Settings::set('preorder_enabled', '1');
        $this->createCustomer();

        $this->postOrder(self::TYPED_NAME);

        $messageId = $this->fetchOnlyMessageTo(self::EMAIL)['ID'];
        try {
            $text = (string) $this->mailpitJson('/message/' . $messageId)['Text'];
        } finally {
            $this->deleteMessage($messageId);
        }
        self::assertStringContainsString('Hej ' . self::STORED_NAME, $text);
        self::assertStringNotContainsString(self::TYPED_NAME, $text);
    }

    private function postOrder(string $name): string
    {
        return $this->post([
            'customer_name'  => $name,
            'customer_email' => self::EMAIL,
            'product_id'     => [(string) $this->createProduct()],
            'quantity'       => ['1'],
        ]);
    }

    /** @param array<string, string|list<string>> $params */
    private function post(array $params): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $params + ['csrf_token' => self::CSRF_TOKEN];
        ob_start();
        PreOrderController::index();
        return (string) ob_get_clean();
    }

    private function get(): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        ob_start();
        PreOrderController::index();
        $page = (string) ob_get_clean();
        $_SESSION[self::SESSION_KEY_FORM_SHOWN_AT] = time() - self::SECONDS_SINCE_FORM_SHOWN;
        return $page;
    }

    private function createProduct(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO products (name, active, price_ore) VALUES (?, 1, ?)')
            ->execute(['customer-input-test-product', self::PRODUCT_PRICE_ORE]);
        return (int) $pdo->lastInsertId();
    }

    private function createCustomer(): void
    {
        Database::getConnection()->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')
            ->execute([self::STORED_NAME, self::EMAIL]);
    }

    private function countAttempts(): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM preorder_rate_limit WHERE hashed_ip = ?');
        $stmt->execute([PreOrderController::clientIpHash()]);
        return (int) $stmt->fetchColumn();
    }

    private function countCustomers(): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM customers WHERE email = ?');
        $stmt->execute([self::EMAIL]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string, mixed> */
    private function fetchOnlyMessageTo(string $recipient): array
    {
        $query = http_build_query(['query' => 'to:"' . $recipient . '"']);
        $result = $this->mailpitJson('/search?' . $query);
        self::assertCount(1, $result['messages'], 'Leftover test mail in Mailpit? Delete it there.');
        return $result['messages'][0];
    }

    /** @return array<string, mixed> */
    private function mailpitJson(string $path): array
    {
        $url = 'http://' . self::MAILPIT_HOST . ':' . self::MAILPIT_API_PORT . '/api/v1' . $path;
        return json_decode((string) file_get_contents($url), true, flags: JSON_THROW_ON_ERROR);
    }

    private function deleteMessage(string $messageId): void
    {
        $context = stream_context_create(['http' => [
            'method'  => 'DELETE',
            'header'  => 'Content-Type: application/json',
            'content' => json_encode(['IDs' => [$messageId]], JSON_THROW_ON_ERROR),
        ]]);
        file_get_contents('http://' . self::MAILPIT_HOST . ':' . self::MAILPIT_API_PORT . '/api/v1/messages', false, $context);
    }
}
