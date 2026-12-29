<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MailpitClient.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/AnonymizedEmail.php';
require_once __DIR__ . '/../../app/Core/MailService.php';

/**
 * An anonymized customer must never get mail, even if a role is ticked again by mistake (75).
 * Needs the bibdev stack. DB rows are rolled back, Mailpit messages deleted.
 */
final class MailAnonymizedRecipientTest extends TestCase
{
    use MailpitClient;

    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const SUBJECT = 'Anonymized recipient test';
    private const CUSTOMER_ID = 987654;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE || getenv('MAIL_SMTP_HOST') !== self::MAILPIT_HOST) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE . ' and MAIL_SMTP_HOST=' . self::MAILPIT_HOST);
        }
        Database::getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
            // Only a failing run (send not refused) leaves a message
            $this->deleteMessagesTo(AnonymizedEmail::forCustomer(self::CUSTOMER_ID));
        }
    }

    public function testRefusesAnonymizedAddressWithoutSending(): void
    {
        $recipient = AnonymizedEmail::forCustomer(self::CUSTOMER_ID);

        try {
            (new MailService())->send($recipient, 'Raderad', self::SUBJECT, '<p>Hej</p>', 'Hej');
            self::fail('send() accepted an anonymized address');
        } catch (RuntimeException) {
        }

        self::assertSame([], $this->messagesTo($recipient));
        $stmt = Database::getConnection()->prepare('SELECT success FROM mail_log WHERE recipient = ? AND subject = ?');
        $stmt->execute([$recipient, self::SUBJECT]);
        self::assertSame([0], array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), 'refusal is logged as a failed send');
    }
}
