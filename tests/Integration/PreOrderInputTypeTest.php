<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Controllers/Public/PreOrderController.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Models/Settings.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';

/**
 * Tampered field types on the public order and reminder forms (29). Needs the bibdev stack.
 * DB rows are rolled back. Separate processes: the header includes _banners.php with require_once.
 */
#[RunTestsInSeparateProcesses]
final class PreOrderInputTypeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_IP = '192.0.2.96'; // TEST-NET-1, never a real visitor
    private const EMAIL = 'input-type-test@example.invalid';
    private const NAME = 'Input Type Test';
    private const SESSION_KEY_FORM_SHOWN_AT = 'preorder_form_shown_at';
    private const SECONDS_SINCE_FORM_SHOWN = 60;
    private const PRODUCT_PRICE_ORE = 10000;
    private const FORM_PATH = '/vinterfoder';
    private const HTTP_BAD_REQUEST = 400;
    private const HTTP_TIMEOUT_SECONDS = 10;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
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
        $connection = Database::getConnection();
        if (getenv('DB_NAME') === self::TEST_DATABASE && $connection->inTransaction()) {
            $connection->rollBack();
        }
    }

    /**
     * Through Router: 400 instead of a TypeError (500). Both forms' first field is sent as an
     * array, so this holds whether the dev site has the order form open or closed.
     */
    public function testTamperedFieldGetsBadRequestOverHttp(): void
    {
        $body = 'customer_email[]=x&reminder_submit=1&reminder_name[]=x';
        $curl = curl_init(rtrim((string) getenv('TEST_BASE_URL'), '/') . self::FORM_PATH);
        curl_setopt_array($curl, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::HTTP_TIMEOUT_SECONDS,
        ]);
        $page = curl_exec($curl);
        self::assertNotFalse($page, 'HTTP request failed: ' . curl_error($curl));

        self::assertSame(self::HTTP_BAD_REQUEST, curl_getinfo($curl, CURLINFO_RESPONSE_CODE));
        self::assertStringContainsString('Ogiltig begäran', $page);
    }

    /** product_id=5 (not a list) passed empty(), the loop added nothing: a zero-item order was saved. */
    public function testProductIdAsStringSavesNoOrder(): void
    {
        Settings::set('preorder_enabled', '1');
        $attemptsBefore = $this->countAttempts();

        $this->assertBadRequest([
            'customer_name'  => self::NAME,
            'customer_email' => self::EMAIL,
            'product_id'     => (string) $this->createProduct(),
            'quantity'       => '1',
        ]);

        self::assertSame(0, $this->countCustomers());
        self::assertSame($attemptsBefore, $this->countAttempts());
    }

    /** The raw quantity was echoed back into the form: an array there was a TypeError in the view. */
    public function testQuantityAsNestedArrayIsBadRequest(): void
    {
        Settings::set('preorder_enabled', '1');

        $this->assertBadRequest([
            'customer_name'  => self::NAME,
            'customer_email' => self::EMAIL,
            'product_id'     => [(string) $this->createProduct()],
            'quantity'       => [['1']],
        ]);

        self::assertSame(0, $this->countCustomers());
    }

    public function testOrderNameAsArrayIsBadRequest(): void
    {
        Settings::set('preorder_enabled', '1');

        $this->assertBadRequest([
            'customer_name'  => [self::NAME],
            'customer_email' => self::EMAIL,
            'product_id'     => [(string) $this->createProduct()],
            'quantity'       => ['1'],
        ]);
    }

    public function testReminderNameAsArrayIsBadRequest(): void
    {
        Settings::set('preorder_enabled', '0');
        $attemptsBefore = $this->countAttempts();

        $this->assertBadRequest([
            'reminder_submit' => '1',
            'reminder_name'   => [self::NAME],
            'reminder_email'  => self::EMAIL,
        ]);

        self::assertSame($attemptsBefore, $this->countAttempts());
    }

    /** A typo in the quantity is the visitor's mistake: a form error, not a 400. */
    public function testNonNumericQuantityShowsFormError(): void
    {
        Settings::set('preorder_enabled', '1');

        $page = $this->post([
            'customer_name'  => self::NAME,
            'customer_email' => self::EMAIL,
            'product_id'     => [(string) $this->createProduct()],
            'quantity'       => ['abc'],
        ]);

        self::assertStringContainsString('Ange ett giltigt antal', $page);
        self::assertSame(0, $this->countCustomers());
    }

    /** @param array<string, mixed> $params */
    private function assertBadRequest(array $params): void
    {
        try {
            $this->post($params);
        } catch (BadRequestException) {
            ob_end_clean();
            $this->addToAssertionCount(1);
            return;
        }
        self::fail('Expected BadRequestException');
    }

    /** @param array<string, mixed> $params */
    private function post(array $params): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $params + ['csrf_token' => self::CSRF_TOKEN];
        ob_start();
        PreOrderController::index();
        return (string) ob_get_clean();
    }

    private function createProduct(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO products (name, active, price_ore) VALUES (?, 1, ?)')
            ->execute(['input-type-test-product', self::PRODUCT_PRICE_ORE]);
        return (int) $pdo->lastInsertId();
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
}
