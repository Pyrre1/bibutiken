<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Settings.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';

/**
 * Post/Redirect/Get on the order form (30): F5 or back after an order must not order again.
 * The 303 header itself is not visible in CLI; scripts/mail-flow-test.py follows it over HTTP.
 * Needs the bibdev stack. DB rows are rolled back, Mailpit messages deleted.
 * Separate processes: the header includes _banners.php with require_once (once per process).
 */
#[RunTestsInSeparateProcesses]
final class PreOrderRedirectTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const MAILPIT_API_PORT = 8025;
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_IP = '192.0.2.96'; // TEST-NET-1, never a real visitor
    private const EMAIL = 'preorder-redirect-test@example.invalid';
    private const SESSION_KEY_FORM_SHOWN_AT = 'preorder_form_shown_at';
    private const SECONDS_SINCE_FORM_SHOWN = 60;
    private const PRODUCT_PRICE_ORE = 10000;
    private const SUCCESS_TEXT = 'Ditt ordernummer är';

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
            $this->deleteTestMail();
        }
    }

    /** A rendered POST response is what F5 re-sends. */
    public function testSuccessfulOrderRendersNoPage(): void
    {
        self::assertSame('', $this->postOrder());
        self::assertSame(1, $this->countOrders());
    }

    public function testPageAfterRedirectShowsOrderNumberOnce(): void
    {
        $this->postOrder();

        $firstPage = $this->get();
        self::assertStringContainsString(self::SUCCESS_TEXT, $firstPage);
        self::assertStringContainsString($this->orderNumber(), $firstPage);
        self::assertStringNotContainsString(self::SUCCESS_TEXT, $this->get());
    }

    /** Double click, or back + resend: the same form must not create a second order. */
    public function testResentOrderWithoutNewPageLoadIsRejected(): void
    {
        $this->postOrder();

        $page = $this->postOrder();

        self::assertStringContainsString('för snabbt', $page);
        self::assertSame(1, $this->countOrders());
    }

    private function postOrder(): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = [
            'csrf_token'     => self::CSRF_TOKEN,
            'customer_name'  => 'Redirect Test',
            'customer_email' => self::EMAIL,
            'product_id'     => [(string) $this->productId()],
            'quantity'       => ['1'],
        ];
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
        return (string) ob_get_clean();
    }

    private function productId(): int
    {
        static $productId = null;
        if ($productId === null) {
            $pdo = Database::getConnection();
            $pdo->prepare('INSERT INTO products (name, active, price_ore) VALUES (?, 1, ?)')
                ->execute(['preorder-redirect-test-product', self::PRODUCT_PRICE_ORE]);
            $productId = (int) $pdo->lastInsertId();
        }
        return $productId;
    }

    private function countOrders(): int
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT COUNT(*) FROM pre_orders o JOIN customers c ON c.id = o.customer_id WHERE c.email = ?'
        );
        $stmt->execute([self::EMAIL]);
        return (int) $stmt->fetchColumn();
    }

    private function orderNumber(): string
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT o.order_number FROM pre_orders o JOIN customers c ON c.id = o.customer_id WHERE c.email = ?'
        );
        $stmt->execute([self::EMAIL]);
        return (string) $stmt->fetchColumn();
    }

    private function deleteTestMail(): void
    {
        $query = http_build_query(['query' => 'to:"' . self::EMAIL . '"']);
        $context = stream_context_create(['http' => ['method' => 'DELETE']]);
        file_get_contents('http://' . self::MAILPIT_HOST . ':' . self::MAILPIT_API_PORT . '/api/v1/search?' . $query, false, $context);
    }
}
