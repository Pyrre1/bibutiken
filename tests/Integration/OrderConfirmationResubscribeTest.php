<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MailpitClient.php';
require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/SubscribeToken.php';
require_once __DIR__ . '/../../app/Models/Settings.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';

/**
 * Re-subscribe line in the order confirmation (28c): since 28 an order never re-adds
 * vinterfoder, so the confirmation offers a signed link instead.
 * Needs the bibdev stack. DB rows are rolled back, Mailpit messages deleted.
 * Separate processes: the header includes _banners.php with require_once (once per process).
 */
#[RunTestsInSeparateProcesses]
final class OrderConfirmationResubscribeTest extends TestCase
{
    use MailpitClient;

    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_IP = '192.0.2.95'; // TEST-NET-1, never a real visitor
    private const EMAIL = 'order-resubscribe-test@example.invalid';
    private const ROLE = 'vinterfoder';
    private const SESSION_KEY_FORM_SHOWN_AT = 'preorder_form_shown_at';
    private const SECONDS_SINCE_FORM_SHOWN = 60;
    private const PRODUCT_PRICE_ORE = 10000;
    private const SUBSCRIBE_PATH = '/prenumerera?';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE || getenv('MAIL_SMTP_HOST') !== self::MAILPIT_HOST) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE . ' and MAIL_SMTP_HOST=' . self::MAILPIT_HOST);
        }
        Database::getConnection()->beginTransaction();
        Settings::set('preorder_enabled', '1');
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
            $this->deleteMessagesTo(self::EMAIL);
        }
    }

    public function testCustomerWithoutRoleGetsSignedLink(): void
    {
        $customerId = $this->createCustomer([]);

        $this->postOrder();

        $token = SubscribeToken::sign($customerId, self::ROLE, getenv('MAIL_SECRET_KEY'));
        $expectedLink = self::SUBSCRIBE_PATH . 'id=' . $customerId . '&roll=' . self::ROLE . '&token=' . $token;
        self::assertStringContainsString($expectedLink, $this->onlyConfirmationText());
    }

    /** New customers get vinterfoder from the order itself (28 decision). */
    public function testNewCustomerGetsNoLink(): void
    {
        $this->postOrder();

        self::assertStringNotContainsString(self::SUBSCRIBE_PATH, $this->onlyConfirmationText());
    }

    public function testSubscribedCustomerGetsNoLink(): void
    {
        $this->createCustomer([self::ROLE]);

        $this->postOrder();

        self::assertStringNotContainsString(self::SUBSCRIBE_PATH, $this->onlyConfirmationText());
    }

    /** The owner's block: still a confirmation (138), but no invitation to season mail (group 3 decision). */
    public function testBlockedCustomerGetsConfirmationWithoutLink(): void
    {
        $this->createCustomer(['ingen_mejl']);

        $this->postOrder();

        self::assertStringNotContainsString(self::SUBSCRIBE_PATH, $this->onlyConfirmationText());
    }

    /** The confirmation is found by its system key, not its editable name (40). */
    public function testRenamedConfirmationTemplateStillSends(): void
    {
        Database::getConnection()->exec(
            "UPDATE mail_templates SET namn = 'Omdöpt bekräftelse' WHERE system_key = 'order_confirmation'"
        );

        $this->postOrder();

        $this->onlyConfirmationText();
    }

    private function onlyConfirmationText(): string
    {
        $messages = $this->messagesTo(self::EMAIL);
        self::assertCount(1, $messages, 'Leftover test mail in Mailpit? Delete it there.');
        return $this->messageText($messages[0]['ID']);
    }

    private function postOrder(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token'     => self::CSRF_TOKEN,
            'customer_name'  => 'Resubscribe Test',
            'customer_email' => self::EMAIL,
            'product_id'     => [(string) $this->createProduct()],
            'quantity'       => ['1'],
        ];
        ob_start();
        PreOrderController::index();
        ob_end_clean();
    }

    /** @param list<string> $roles */
    private function createCustomer(array $roles): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Resubscribe Test', self::EMAIL]);
        $customerId = (int) $pdo->lastInsertId();
        foreach ($roles as $role) {
            $pdo->prepare('INSERT INTO customer_role_assignments (customer_id, role_id)
                           SELECT ?, id FROM customer_roles WHERE name = ?')->execute([$customerId, $role]);
        }
        return $customerId;
    }

    private function createProduct(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO products (name, active, price_ore) VALUES (?, 1, ?)')
            ->execute(['order-resubscribe-test-product', self::PRODUCT_PRICE_ORE]);
        return (int) $pdo->lastInsertId();
    }
}
