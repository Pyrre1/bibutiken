<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/AnonymizedEmail.php';
require_once __DIR__ . '/../../app/Core/MailService.php';

/**
 * mail_log is pruned lazily on every logged send (130, 143): all rows after 2 years,
 * rows without customer (unconfirmed reminder sign-ups) after 90 days.
 * Sending to an anonymized address logs without SMTP. Every test is rolled back.
 */
final class MailLogRetentionTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const SUBJECT = 'Mail log retention test';
    private const TRIGGER_CUSTOMER_ID = 987655;
    private const CUSTOMER_ID = 1;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testPrunesOldRowsOnNextLoggedSend(): void
    {
        $tooOld           = $this->logRow('a@example.invalid', self::CUSTOMER_ID, '-3 years');
        $keptWithCustomer = $this->logRow('b@example.invalid', self::CUSTOMER_ID, '-1 year');
        $unlinkedOld      = $this->logRow('c@example.invalid', null, '-100 days');
        $unlinkedNew      = $this->logRow('d@example.invalid', null, '-10 days');

        $this->triggerLoggedSend();

        self::assertFalse($this->exists($tooOld));
        self::assertTrue($this->exists($keptWithCustomer));
        self::assertFalse($this->exists($unlinkedOld));
        self::assertTrue($this->exists($unlinkedNew));
    }

    private function triggerLoggedSend(): void
    {
        try {
            (new MailService())->send(AnonymizedEmail::forCustomer(self::TRIGGER_CUSTOMER_ID), 'Raderad', self::SUBJECT, '<p>Hej</p>', 'Hej');
        } catch (RuntimeException) {
            // Refused by design (75); the refusal is still logged, which runs the prune
        }
    }

    private function logRow(string $recipient, ?int $customerId, string $age): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO mail_log (recipient, subject, customer_id, success, sent_at) VALUES (?, ?, ?, 1, ?)')
            ->execute([$recipient, self::SUBJECT, $customerId, date('Y-m-d H:i:s', strtotime($age))]);
        return (int) $pdo->lastInsertId();
    }

    private function exists(int $id): bool
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM mail_log WHERE id = ?');
        $stmt->execute([$id]);
        return (int) $stmt->fetchColumn() === 1;
    }
}
