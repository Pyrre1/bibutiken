<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/MailpitClient.php';
require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/MailService.php';

/**
 * One MailService keeps one SMTP connection for many sends (54): a bulk batch must not
 * reconnect per mail, and nothing from one mail may leak into the next.
 * Needs the bibdev stack. DB rows are rolled back, Mailpit messages deleted.
 */
final class MailServiceConnectionTest extends TestCase
{
    use MailpitClient;

    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const FIRST_RECIPIENT = 'connection-first@example.invalid';
    private const SECOND_RECIPIENT = 'connection-second@example.invalid';
    private const INVALID_ADDRESS = 'not-an-address';
    private const ROLE = 'vinterfoder';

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
            $this->deleteMessagesTo(self::FIRST_RECIPIENT);
            $this->deleteMessagesTo(self::SECOND_RECIPIENT);
        }
    }

    public function testConnectionStaysOpenBetweenSends(): void
    {
        $mailer = new MailService();

        $mailer->send(self::FIRST_RECIPIENT, 'Test', 'First', '<p>Hej</p>', 'Hej');

        self::assertTrue($this->phpMailerOf($mailer)->getSMTPInstance()->connected());
    }

    public function testSecondMailCarriesNothingFromTheFirst(): void
    {
        $mailer = new MailService();

        $mailer->send(self::FIRST_RECIPIENT, 'Test', 'First', '<p>Hej</p>', 'Hej', [], self::ROLE, $this->insertCustomer());
        $mailer->send(self::SECOND_RECIPIENT, 'Test', 'Second', '<p>Hej</p>', 'Hej');

        self::assertCount(1, $this->messagesTo(self::FIRST_RECIPIENT), 'first recipient got the second mail too');
        $second = $this->messagesTo(self::SECOND_RECIPIENT);
        self::assertCount(1, $second);
        self::assertSame([self::SECOND_RECIPIENT], array_column($second[0]['To'], 'Address'));
        self::assertArrayNotHasKey('List-Unsubscribe', $this->headersOf($second[0]['ID']), 'unsubscribe header leaked');
    }

    public function testSendAfterAFailedSendStillWorks(): void
    {
        $mailer = new MailService();
        try {
            $mailer->send(self::INVALID_ADDRESS, 'Test', 'Bad', '<p>Hej</p>', 'Hej');
            self::fail('Invalid address was accepted');
        } catch (RuntimeException) {
            // expected: the batch counts it as failed and goes on
        }

        $mailer->send(self::SECOND_RECIPIENT, 'Test', 'After failure', '<p>Hej</p>', 'Hej');

        $messages = $this->messagesTo(self::SECOND_RECIPIENT);
        self::assertCount(1, $messages);
        self::assertSame([self::SECOND_RECIPIENT], array_column($messages[0]['To'], 'Address'));
    }

    /** Reflection, not a public getter: the connection is an internal detail no caller should touch. */
    private function phpMailerOf(MailService $mailer): PHPMailer
    {
        $property = new ReflectionProperty(MailService::class, 'phpMailer');
        $phpMailer = $property->getValue($mailer);
        self::assertInstanceOf(PHPMailer::class, $phpMailer);
        return $phpMailer;
    }

    private function insertCustomer(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Test', self::FIRST_RECIPIENT]);
        return (int) $pdo->lastInsertId();
    }

    /** @return array<string, list<string>> */
    private function headersOf(string $messageId): array
    {
        return $this->mailpitJson('/message/' . $messageId . '/headers');
    }
}
