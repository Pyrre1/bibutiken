<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/MailService.php';
require_once __DIR__ . '/../../app/Core/BulkMailSender.php';
require_once __DIR__ . '/../../app/Models/MailBatch.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Models/BlockedEmail.php';

/** Records sends instead of mailing; throws when told to, like an SMTP failure. */
final class RecordingMailer extends MailService
{
    /** @var list<int> order ids, one entry per send */
    public array $sentOrderIds = [];
    public bool $fail = false;
    /** Runs after each recorded send, e.g. to cancel the batch mid-part like the owner's Avbryt. */
    public ?Closure $afterSend = null;

    public function send(
        string $toEmail,
        string $toName,
        string $subject,
        string $bodyHtml,
        string $bodyPlain,
        array $vars = [],
        ?string $role = null,
        ?int $customerId = null,
        ?int $orderId = null
    ): true {
        if ($this->fail) {
            throw new RuntimeException('Mailfel: test failure');
        }
        $this->sentOrderIds[] = $orderId;
        if ($this->afterSend !== null) {
            ($this->afterSend)();
        }
        return true;
    }
}

/**
 * Bulk mail batches (58): every order mailed at most once per batch, resumable, one open batch per type.
 * Needs the bibdev database. Every test is rolled back.
 */
final class MailBatchSendTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const EMAIL = 'mail-batch-test@example.invalid';
    private const SUBJECT = 'Dina varor har anlänt';
    private const BODY = "Hej {namn},\n{varor}";
    // Part limit that covers every test batch, for tests about the batch rather than the pace
    private const WHOLE_BATCH = 100;
    private const LIVE_INTERVAL_SECONDS = 15;

    private RecordingMailer $mailer;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        // A batch left open on dev would block create(); closed only inside this rolled-back transaction
        Database::getConnection()->exec('UPDATE mail_batches SET open_type = NULL, cancelled_at = NOW() WHERE open_type IS NOT NULL');
        $this->mailer = new RecordingMailer();
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testSendsEachOrderOnceAndFinishes(): void
    {
        $orderIds = $this->createOrders(3);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);

        $first  = $this->sender()->sendNext($batchId, self::WHOLE_BATCH);
        $second = $this->sender()->sendNext($batchId, self::WHOLE_BATCH);

        self::assertSame(3, $first['sent']);
        self::assertSame(0, $second['sent']);
        self::assertSame($orderIds, $this->mailer->sentOrderIds);
        self::assertNull(MailBatch::find($batchId)['open_type'], 'batch finished');
        self::assertSame(3, $this->countOrdersWith('info_sent_at IS NOT NULL', $orderIds));
    }

    /** Double click / second tab: the row the other request claimed first is not mailed again. */
    public function testSkipsRowClaimedByAnotherRequest(): void
    {
        $orderIds = $this->createOrders(2);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);

        self::assertTrue(MailBatch::claim($batchId, $orderIds[0]));
        // MariaDB rowCount() counts changed rows: a same-second re-claim writes the same NOW() and
        // reports 0 even without the guard. Backdating makes a missing guard visible.
        Database::getConnection()
            ->prepare('UPDATE mail_batch_orders SET claimed_at = DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE batch_id = ? AND order_id = ?')
            ->execute([$batchId, $orderIds[0]]);
        self::assertFalse(MailBatch::claim($batchId, $orderIds[0]), 'second claim of the same row');
        $this->sender()->sendNext($batchId);

        self::assertSame([$orderIds[1]], $this->mailer->sentOrderIds);
    }

    public function testSendsAtMostTheLimitAndStaysOpen(): void
    {
        $orderIds = $this->createOrders(3);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);

        $result = $this->sender()->sendNext($batchId, 2);

        self::assertSame(2, $result['sent']);
        $batch = MailBatch::find($batchId);
        self::assertSame(MailBatch::TYPE_ARRIVAL, $batch['open_type']);
        self::assertSame(1, (int) $batch['unclaimed_count']);
    }

    public function testFailedSendStaysInQueueAndOrderUnmarked(): void
    {
        $orderIds = $this->createOrders(1);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);

        $this->mailer->fail = true;
        $failed = $this->sender()->sendNext($batchId);
        self::assertSame(1, $failed['failed']);
        self::assertSame(0, $this->countOrdersWith('info_sent_at IS NOT NULL', $orderIds));
        self::assertSame(MailBatch::TYPE_ARRIVAL, MailBatch::find($batchId)['open_type'], 'still open');

        $this->mailer->fail = false;
        $retry = $this->sender()->sendNext($batchId);
        self::assertSame(1, $retry['sent']);
    }

    public function testOrderPickedUpSinceSnapshotIsSkipped(): void
    {
        $orderIds = $this->createOrders(1);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);
        PreOrder::setDelivered($orderIds[0], true);

        $result = $this->sender()->sendNext($batchId);

        self::assertSame(1, $result['skipped']);
        self::assertSame([], $this->mailer->sentOrderIds);
        self::assertNull(MailBatch::find($batchId)['open_type'], 'batch finished');
    }

    /** Skipped, not failed: a failed row is retried and would hold up the queue (141, 153). */
    public function testBlockedRecipientIsSkipped(): void
    {
        $orderIds = $this->createOrders(1);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);
        BlockedEmail::add(self::EMAIL, 'test');

        $result = $this->sender()->sendNext($batchId);

        self::assertSame(1, $result['skipped']);
        self::assertSame([], $this->mailer->sentOrderIds);
        self::assertNull(MailBatch::find($batchId)['open_type'], 'batch finished');
    }

    public function testOnlyOneOpenBatchPerType(): void
    {
        $orderIds = $this->createOrders(1);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);

        self::assertNull(MailBatch::create(MailBatch::TYPE_ARRIVAL, self::SUBJECT, self::BODY, $orderIds));
        self::assertNotNull(MailBatch::create(MailBatch::TYPE_REMINDER, self::SUBJECT, self::BODY, $orderIds), 'other type');

        MailBatch::cancel($batchId);
        self::assertNotNull(MailBatch::create(MailBatch::TYPE_ARRIVAL, self::SUBJECT, self::BODY, $orderIds), 'after cancel');
    }

    public function testCancelledBatchSendsNothing(): void
    {
        $orderIds = $this->createOrders(1);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);
        MailBatch::cancel($batchId);

        $this->sender()->sendNext($batchId);

        self::assertSame([], $this->mailer->sentOrderIds);
        self::assertFalse(MailBatch::claim($batchId, $orderIds[0]));
    }

    /** Avbryt while a part is sending: the part stops at its next mail, not after the whole part. */
    public function testCancelMidPartStopsAtNextMail(): void
    {
        $orderIds = $this->createOrders(3);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);
        $this->mailer->afterSend = fn() => MailBatch::cancel($batchId);

        $result = $this->sender()->sendNext($batchId, self::WHOLE_BATCH);

        self::assertSame(1, $result['sent']);
        self::assertSame([$orderIds[0]], $this->mailer->sentOrderIds);
    }

    public function testReminderStampsReminderColumns(): void
    {
        $orderIds = $this->createOrders(1);
        $batchId  = $this->createBatch(MailBatch::TYPE_REMINDER, $orderIds);

        $this->sender()->sendNext($batchId);

        self::assertSame(1, $this->countOrdersWith('paminnelse_sent_at IS NOT NULL AND reminders_count = 1', $orderIds));
    }

    /** one.com cap (54 follow-up): a mail right after the last one is held back, not sent. */
    public function testPacedSenderHoldsBackAMailWithinTheInterval(): void
    {
        $this->forgetEarlierSends();
        $orderIds = $this->createOrders(3);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);
        $paced    = new BulkMailSender($this->mailer, self::LIVE_INTERVAL_SECONDS);

        $first  = $paced->sendNext($batchId, self::WHOLE_BATCH);
        $second = $paced->sendNext($batchId, self::WHOLE_BATCH);

        self::assertSame(1, $first['sent'], 'one mail per part, whatever the limit');
        self::assertTrue($second['throttled']);
        self::assertSame([$orderIds[0]], $this->mailer->sentOrderIds);
        self::assertGreaterThan(0, $paced->msUntilNextSend());
    }

    public function testPacedSenderSendsAgainAfterTheInterval(): void
    {
        $this->forgetEarlierSends();
        $orderIds = $this->createOrders(2);
        $batchId  = $this->createBatch(MailBatch::TYPE_ARRIVAL, $orderIds);
        $paced    = new BulkMailSender($this->mailer, self::LIVE_INTERVAL_SECONDS);
        $paced->sendNext($batchId);
        Database::getConnection()
            ->prepare('UPDATE mail_batch_orders SET sent_at = DATE_SUB(sent_at, INTERVAL ? SECOND) WHERE batch_id = ?')
            ->execute([self::LIVE_INTERVAL_SECONDS, $batchId]);

        $result = $paced->sendNext($batchId);

        self::assertSame(1, $result['sent']);
        self::assertSame([$orderIds[0], $orderIds[1]], $this->mailer->sentOrderIds);
    }

    /** Unpaced: tests here are about claims and states, not the host's cap. */
    private function sender(): BulkMailSender
    {
        return new BulkMailSender($this->mailer, 0);
    }

    /** Dev sends from earlier runs must not hold back this test's first mail (rolled back). */
    private function forgetEarlierSends(): void
    {
        Database::getConnection()->exec('UPDATE mail_batch_orders SET sent_at = DATE_SUB(sent_at, INTERVAL 1 DAY) WHERE sent_at IS NOT NULL');
    }

    /** @param list<int> $orderIds */
    private function createBatch(string $type, array $orderIds): int
    {
        $batchId = MailBatch::create($type, self::SUBJECT, self::BODY, $orderIds);
        self::assertNotNull($batchId);
        return $batchId;
    }

    /** @return list<int> */
    private function createOrders(int $count): array
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Batch Test', self::EMAIL]);
        $customerId = (int) $pdo->lastInsertId();
        $orderIds = [];
        for ($i = 1; $i <= $count; $i++) {
            $pdo->prepare('INSERT INTO pre_orders (order_number, customer_id) VALUES (?, ?)')
                ->execute(['TEST-BATCH-' . $i, $customerId]);
            $orderId = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO pre_order_items (pre_order_id, product_id, quantity, unit_price_ore)
                           SELECT ?, MIN(id), 1, 100 FROM products')->execute([$orderId]);
            $orderIds[] = $orderId;
        }
        return $orderIds;
    }

    /** @param list<int> $orderIds */
    private function countOrdersWith(string $condition, array $orderIds): int
    {
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $stmt = Database::getConnection()->prepare("SELECT COUNT(*) FROM pre_orders WHERE id IN ($placeholders) AND $condition");
        $stmt->execute($orderIds);
        return (int) $stmt->fetchColumn();
    }
}
