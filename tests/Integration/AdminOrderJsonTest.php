<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MailpitClient.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/MailService.php';
require_once __DIR__ . '/../../app/Core/BulkMailSender.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminOrderController.php';

/**
 * Fetch actions on /admin/ordrar answer JSON with ok (65) and drive the batch send part by part.
 * Needs the bibdev stack. DB rows are rolled back, Mailpit messages deleted.
 * Separate processes: the admin header uses require_once.
 */
#[RunTestsInSeparateProcesses]
final class AdminOrderJsonTest extends TestCase
{
    use MailpitClient;

    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const EMAIL = 'admin-order-json-test@example.invalid';
    private const SUBJECT = 'Dina varor har anlänt';
    private const LIVE_INTERVAL_SECONDS = '15';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE || getenv('MAIL_SMTP_HOST') !== self::MAILPIT_HOST) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE . ' and MAIL_SMTP_HOST=' . self::MAILPIT_HOST);
        }
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        // Only this test's orders may get mail: everything else counts as mailed, inside the rolled-back transaction
        $pdo->exec('UPDATE pre_orders SET info_sent_at = NOW() WHERE info_sent_at IS NULL');
        $pdo->exec('UPDATE mail_batches SET open_type = NULL, cancelled_at = NOW() WHERE open_type IS NOT NULL');
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        $_SERVER['REQUEST_METHOD'] = 'POST';
        // Unpaced unless a test sets it: dev.env's pace would hold back back-to-back parts
        $_ENV['MAIL_SEND_INTERVAL_SECONDS'] = '0';
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
            $this->deleteMessagesTo(self::EMAIL);
        }
    }

    /** Was a 200 HTML page with the error inside, so the JS flipped the icon anyway. */
    public function testCsrfFailureIs403Json(): void
    {
        $answer = $this->post(['csrf_token' => 'wrong', 'action' => 'set_delivered', 'order_id' => '1', 'delivered' => '1']);

        self::assertSame(403, http_response_code());
        self::assertFalse($answer['ok']);
    }

    public function testSetDeliveredAnswersOk(): void
    {
        $orderId = $this->createOrders(1)[0];

        $answer = $this->post(['action' => 'set_delivered', 'order_id' => (string) $orderId, 'delivered' => '1']);

        self::assertTrue($answer['ok']);
        self::assertSame('1', $this->orderColumn($orderId, 'is_delivered'));
    }

    public function testRecipientCountAnswersOk(): void
    {
        $this->createOrders(2);

        $answer = $this->post(['action' => 'get_recipient_count', 'mail_type' => 'info', 'exclude_sent' => '1']);

        self::assertTrue($answer['ok']);
        self::assertSame(2, $answer['count']);
    }

    public function testSendWithoutRecipientsIs422(): void
    {
        $answer = $this->post($this->sendFields());

        self::assertSame(422, http_response_code());
        self::assertSame('Inga mottagare matchade filtren.', $answer['error']);
    }

    /** Create only: the page shows "0 av N" and can cancel before the first mail. */
    public function testSendCreatesBatchWithoutSending(): void
    {
        $this->createOrders(1);

        $answer = $this->post($this->sendFields());

        self::assertTrue($answer['ok']);
        self::assertSame(['sent' => 0, 'done' => 0, 'total' => 1, 'finished' => false, 'cancelled' => false],
            $this->pick($answer, ['sent', 'done', 'total', 'finished', 'cancelled']));
        self::assertCount(0, $this->messagesTo(self::EMAIL));
    }

    /** More orders than one part: each continue sends one part until the batch is finished. */
    public function testContinueSendsPartByPart(): void
    {
        $orderIds = $this->createOrders(BulkMailSender::BATCH_SIZE + 1);
        $created  = $this->post($this->sendFields());

        $first  = $this->continueBatch($created['batch_id']);
        $second = $this->continueBatch($created['batch_id']);

        self::assertSame(['sent' => BulkMailSender::BATCH_SIZE, 'remaining' => 1, 'finished' => false],
            $this->pick($first, ['sent', 'remaining', 'finished']));
        self::assertSame(['sent' => 1, 'remaining' => 0, 'finished' => true],
            $this->pick($second, ['sent', 'remaining', 'finished']));
        // Resumed in another tab, the closing text must still count the whole batch
        self::assertSame(BulkMailSender::BATCH_SIZE + 1, $second['batch_sent']);
        self::assertNotNull($this->orderColumn($orderIds[0], 'info_sent_at'));
    }

    /** Paced: a continue right after a mail sends nothing and tells the page how long to wait. */
    public function testContinueTooSoonIsThrottledWithPause(): void
    {
        $_ENV['MAIL_SEND_INTERVAL_SECONDS'] = self::LIVE_INTERVAL_SECONDS;
        // Dev sends from earlier runs must not hold back the first mail (rolled back)
        Database::getConnection()->exec('UPDATE mail_batch_orders SET sent_at = DATE_SUB(sent_at, INTERVAL 1 DAY) WHERE sent_at IS NOT NULL');
        $this->createOrders(2);
        $created = $this->post($this->sendFields());

        $first  = $this->continueBatch($created['batch_id']);
        $second = $this->continueBatch($created['batch_id']);

        self::assertSame(['sent' => 1, 'throttled' => false, 'interval_ms' => 15000],
            $this->pick($first, ['sent', 'throttled', 'interval_ms']));
        self::assertSame(['sent' => 0, 'throttled' => true, 'remaining' => 1],
            $this->pick($second, ['sent', 'throttled', 'remaining']));
        self::assertGreaterThan(0, $second['pause_ms']);
    }

    public function testContinueOfFinishedBatchIs409(): void
    {
        $this->createOrders(1);
        $created = $this->post($this->sendFields());
        $this->continueBatch($created['batch_id']);

        $answer = $this->continueBatch($created['batch_id']);

        self::assertSame(409, http_response_code());
        self::assertFalse($answer['ok']);
    }

    public function testCancelAnswersCancelledProgress(): void
    {
        $this->createOrders(2);
        $created = $this->post($this->sendFields());

        $answer = $this->post(['action' => 'cancel_mail_batch', 'batch_id' => (string) $created['batch_id']]);

        self::assertTrue($answer['ok']);
        self::assertSame(['done' => 0, 'total' => 2, 'finished' => false, 'cancelled' => true],
            $this->pick($answer, ['done', 'total', 'finished', 'cancelled']));
        self::assertCount(0, $this->messagesTo(self::EMAIL));
    }

    /** @return array<string, mixed> */
    private function continueBatch(int $batchId): array
    {
        return $this->post(['action' => 'continue_mail_batch', 'batch_id' => (string) $batchId]);
    }

    /**
     * @param array<string, mixed> $answer
     * @param list<string> $keys
     * @return array<string, mixed> the keys in the given order
     */
    private function pick(array $answer, array $keys): array
    {
        return array_merge(array_flip($keys), array_intersect_key($answer, array_flip($keys)));
    }

    /** @return array<string, string> */
    private function sendFields(): array
    {
        return ['action' => 'send_info_mail', 'exclude_sent' => '1', 'mail_subject' => self::SUBJECT, 'mail_body' => "Hej {namn},\n{varor}"];
    }

    /**
     * @param array<string, string> $post
     * @return array<string, mixed>
     */
    private function post(array $post): array
    {
        $_POST = $post + ['csrf_token' => self::CSRF_TOKEN];
        ob_start();
        AdminOrderController::index();
        $output = (string) ob_get_clean();
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return list<int> */
    private function createOrders(int $count): array
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Json Test', self::EMAIL]);
        $customerId = (int) $pdo->lastInsertId();
        $orderIds = [];
        for ($i = 1; $i <= $count; $i++) {
            $pdo->prepare('INSERT INTO pre_orders (order_number, customer_id) VALUES (?, ?)')
                ->execute(['TEST-JSON-' . $i, $customerId]);
            $orderId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO pre_order_items (pre_order_id, product_id, quantity, unit_price_ore)
                           SELECT ?, MIN(id), 1, 100 FROM products')->execute([$orderId]);
            $orderIds[] = $orderId;
        }
        return $orderIds;
    }

    private function orderColumn(int $orderId, string $column): ?string
    {
        $stmt = Database::getConnection()->prepare("SELECT $column FROM pre_orders WHERE id = ?");
        $stmt->execute([$orderId]);
        $value = $stmt->fetchColumn();
        return $value === null ? null : (string) $value;
    }
}
