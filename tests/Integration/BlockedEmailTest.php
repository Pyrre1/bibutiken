<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MailpitClient.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Core/MailService.php';
require_once __DIR__ . '/../../app/Core/ReminderConfirmToken.php';
require_once __DIR__ . '/../../app/Core/SubscribeToken.php';
require_once __DIR__ . '/../../app/Models/Settings.php';
require_once __DIR__ . '/../../app/Models/Customer.php';
require_once __DIR__ . '/../../app/Models/BlockedEmail.php';
require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';
require_once __DIR__ . '/../../app/Controllers/Public/SubscribeController.php';
require_once __DIR__ . '/../../app/Controllers/Admin/CustomerController.php';

/**
 * Owner's block list (141): a blocked address is never mailed and can't be signed up or ordered for.
 * Needs the bibdev stack. DB rows are rolled back, Mailpit messages deleted.
 * Separate processes: public and admin headers use require_once.
 */
#[RunTestsInSeparateProcesses]
final class BlockedEmailTest extends TestCase
{
    use MailpitClient;

    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_IP = '192.0.2.95'; // TEST-NET-1, never a real visitor
    private const EMAIL = 'blocked-test@example.invalid';
    private const NAME = 'Spärrad Test';
    private const REASON = 'Bad om att slippa mejl, telefon 2026-12-29';
    private const SESSION_KEY_FORM_SHOWN_AT = 'preorder_form_shown_at';
    private const SECONDS_SINCE_FORM_SHOWN = 60;
    private const SECONDS_LEFT = 3600;
    private const ROLE = 'vinterfoder';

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
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
            // Only a failing run (block ignored) leaves a message
            $this->deleteMessagesTo(self::EMAIL);
        }
    }

    public function testMatchIgnoresCaseAndSpaces(): void
    {
        BlockedEmail::add(self::EMAIL, self::REASON);

        self::assertTrue(BlockedEmail::isBlocked(' ' . strtoupper(self::EMAIL) . ' '));
        self::assertFalse(BlockedEmail::isBlocked('other-' . self::EMAIL));
    }

    /** The list holds the objection, not the address. */
    public function testStoresNoPlainAddress(): void
    {
        BlockedEmail::add(self::EMAIL, self::REASON);

        $stored = Database::getConnection()->query('SELECT email_hmac FROM blocked_emails')->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotContains(self::EMAIL, $stored);
        self::assertNotContains(hash('sha256', self::EMAIL), $stored);
    }

    public function testMailServiceRefusesBlockedAddressAndLogsNoAddress(): void
    {
        BlockedEmail::add(self::EMAIL, self::REASON);

        try {
            (new MailService())->send(self::EMAIL, self::NAME, 'Blocked test', '<p>Hej</p>', 'Hej');
            self::fail('send() accepted a blocked address');
        } catch (RuntimeException) {
        }

        self::assertSame([], $this->messagesTo(self::EMAIL));
        self::assertSame(0, $this->countMailLog(self::EMAIL), 'the blocked address is not written to the log');
    }

    public function testOrderFormRefusesBlockedAddress(): void
    {
        Settings::set('preorder_enabled', '1');
        BlockedEmail::add(self::EMAIL, self::REASON);

        $page = $this->postPreOrderForm([
            'customer_name'  => self::NAME,
            'customer_email' => strtoupper(self::EMAIL),
            'product_id'     => [(string) $this->createProduct()],
            'quantity'       => ['1'],
        ]);

        self::assertStringContainsString('Vi kan inte ta emot beställningar till den här e-postadressen', $page);
        self::assertSame(0, $this->countCustomers());
    }

    /** Same page as a sent link: the form says nothing about the block. */
    public function testReminderFormSendsNothingToBlockedAddress(): void
    {
        Settings::set('preorder_enabled', '0');
        BlockedEmail::add(self::EMAIL, self::REASON);
        $throttleRowsBefore = $this->countRows('reminder_confirm_sent');

        $page = $this->postPreOrderForm([
            'reminder_submit' => '',
            'reminder_name'   => self::NAME,
            'reminder_email'  => self::EMAIL,
        ]);

        self::assertStringContainsString('klicka på länken i mejlet', $page);
        self::assertSame([], $this->messagesTo(self::EMAIL));
        self::assertSame($throttleRowsBefore, $this->countRows('reminder_confirm_sent'), 'no send slot taken');
    }

    /** A link mailed before the block must not add the address afterwards. */
    public function testReminderConfirmLinkRefusesBlockedAddress(): void
    {
        BlockedEmail::add(self::EMAIL, self::REASON);
        $expiresAt = time() + self::SECONDS_LEFT;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'epost'      => self::EMAIL,
            'namn'       => self::NAME,
            'giltig'     => (string) $expiresAt,
            'token'      => ReminderConfirmToken::sign($expiresAt, self::EMAIL, self::NAME, getenv('MAIL_SECRET_KEY')),
            'csrf_token' => self::CSRF_TOKEN,
        ];

        $page = $this->capture(fn() => SubscribeController::confirmReminder());

        self::assertStringContainsString('kan inte läggas till', $page);
        self::assertSame(0, $this->countCustomers());
    }

    public function testSubscribeLinkRefusesBlockedCustomer(): void
    {
        $customerId = $this->createCustomer();
        BlockedEmail::add(self::EMAIL, self::REASON);
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'id'         => (string) $customerId,
            'roll'       => self::ROLE,
            'token'      => SubscribeToken::sign($customerId, self::ROLE, getenv('MAIL_SECRET_KEY')),
            'csrf_token' => self::CSRF_TOKEN,
        ];

        $page = $this->capture(fn() => SubscribeController::index());

        self::assertStringContainsString('kan inte läggas till', $page);
        self::assertNull(Customer::getCustomerWithRole($customerId, self::ROLE));
    }

    public function testAdminAddsBlock(): void
    {
        $page = $this->postAdmin(['action' => 'block_email', 'email' => self::EMAIL, 'reason' => self::REASON]);

        self::assertStringContainsString('Adressen är spärrad', $page);
        self::assertTrue(BlockedEmail::isBlocked(self::EMAIL));
        self::assertStringContainsString(Security::e(self::REASON), $page, 'listed by reason');
        self::assertStringNotContainsString(self::EMAIL, $page, 'the address is not echoed back');
    }

    public function testAdminAddNeedsReasonAndValidAddress(): void
    {
        $rowsBefore = $this->countRows('blocked_emails');

        $this->postAdmin(['action' => 'block_email', 'email' => self::EMAIL, 'reason' => ' ']);
        $this->postAdmin(['action' => 'block_email', 'email' => 'not-an-email', 'reason' => self::REASON]);

        self::assertSame($rowsBefore, $this->countRows('blocked_emails'));
    }

    public function testAdminCheckTellsWhetherBlocked(): void
    {
        $before = $this->postAdmin(['action' => 'check_blocked', 'email' => self::EMAIL]);
        BlockedEmail::add(self::EMAIL, self::REASON);
        $after = $this->postAdmin(['action' => 'check_blocked', 'email' => self::EMAIL]);

        self::assertStringContainsString('Adressen är inte spärrad', $before);
        self::assertStringContainsString('Spärrad sedan', $after);
        self::assertStringContainsString(Security::e(self::REASON), $after);
    }

    public function testAdminRemovesBlockWhenAddressIsTypedAgain(): void
    {
        BlockedEmail::add(self::EMAIL, self::REASON);
        $blockId = BlockedEmail::findByEmail(self::EMAIL)['id'];

        $page = $this->postAdmin(['action' => 'unblock_email', 'block_id' => (string) $blockId, 'email' => ' ' . strtoupper(self::EMAIL)]);

        self::assertStringContainsString('Spärren borttagen', $page);
        self::assertFalse(BlockedEmail::isBlocked(self::EMAIL));
    }

    /** The retyped address guards against lifting the wrong row: a mismatch changes nothing. */
    public function testAdminUnblockWithOtherAddressKeepsBlock(): void
    {
        BlockedEmail::add(self::EMAIL, self::REASON);
        BlockedEmail::add('other-' . self::EMAIL, self::REASON);
        $blockId = BlockedEmail::findByEmail(self::EMAIL)['id'];

        $page = $this->postAdmin(['action' => 'unblock_email', 'block_id' => (string) $blockId, 'email' => 'other-' . self::EMAIL]);

        self::assertStringContainsString('stämmer inte', $page);
        self::assertTrue(BlockedEmail::isBlocked(self::EMAIL));
        self::assertTrue(BlockedEmail::isBlocked('other-' . self::EMAIL));
    }

    public function testAdminUnblockWithoutAddressKeepsBlock(): void
    {
        BlockedEmail::add(self::EMAIL, self::REASON);
        $blockId = BlockedEmail::findByEmail(self::EMAIL)['id'];

        $this->postAdmin(['action' => 'unblock_email', 'block_id' => (string) $blockId]);

        self::assertTrue(BlockedEmail::isBlocked(self::EMAIL));
    }

    /** Own dialog with the address field, not the browser's confirm() (user 2026-12-30). */
    public function testRemoveButtonsOpenUnblockDialog(): void
    {
        BlockedEmail::add(self::EMAIL, self::REASON);

        $page = $this->postAdmin(['action' => 'check_blocked', 'email' => self::EMAIL]);

        self::assertStringContainsString('<dialog id="modal-unblock"', $page);
        self::assertSame(count(BlockedEmail::all()) + 1, substr_count($page, 'class="js-unblock"'), 'one per list row + the check result');
        self::assertStringNotContainsString('confirm(\'Ta bort spärren', $page);
    }

    public function testAdminBlockWithBadCsrfChangesNothing(): void
    {
        $this->postAdmin(['action' => 'block_email', 'email' => self::EMAIL, 'reason' => self::REASON, 'csrf_token' => 'wrong']);

        self::assertFalse(BlockedEmail::isBlocked(self::EMAIL));
    }

    /** @param array<string, string|list<string>> $params */
    private function postPreOrderForm(array $params): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $params + ['csrf_token' => self::CSRF_TOKEN];
        return $this->capture(fn() => PreOrderController::index());
    }

    /** @param array<string, string> $params */
    private function postAdmin(array $params): string
    {
        $_SESSION['admin_id'] = 1;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET  = [];
        $_POST = $params + ['csrf_token' => self::CSRF_TOKEN];
        return $this->capture(fn() => CustomerController::index());
    }

    private function capture(Closure $action): string
    {
        ob_start();
        try {
            $action();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }

    private function countRows(string $table): int
    {
        return (int) Database::getConnection()->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    private function createCustomer(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute([self::NAME, self::EMAIL]);
        return (int) $pdo->lastInsertId();
    }

    private function createProduct(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO products (name, active, price_ore) VALUES (?, 1, ?)')->execute(['blocked-test-product', 10000]);
        return (int) $pdo->lastInsertId();
    }

    private function countCustomers(): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM customers WHERE email = ?');
        $stmt->execute([self::EMAIL]);
        return (int) $stmt->fetchColumn();
    }

    private function countMailLog(string $email): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM mail_log WHERE recipient = ?');
        $stmt->execute([$email]);
        return (int) $stmt->fetchColumn();
    }
}
