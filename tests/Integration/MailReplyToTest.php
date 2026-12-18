<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/MailService.php';

/**
 * Sends mail to the local Mailpit and reads it back through Mailpit's API.
 * Needs the bibdev stack. DB rows are rolled back, Mailpit messages deleted.
 */
final class MailReplyToTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const MAILPIT_API_PORT = 8025;
    private const TEST_RECIPIENT = 'reply-to-test@example.invalid';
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
        }
    }

    /** Replies went to MAIL_FROM (webb@), a send-only mailbox nobody reads. */
    public function testReplyToIsContactEmailAndFromIsSender(): void
    {
        (new MailService())->send(self::TEST_RECIPIENT, 'Test', 'Reply-To test', '<p>Hej</p>', 'Hej');

        $message = $this->fetchOnlyMessageTo(self::TEST_RECIPIENT);
        $this->deleteMessage($message['ID']);

        self::assertSame(getenv('CONTACT_EMAIL'), $message['ReplyTo'][0]['Address']);
        self::assertSame(getenv('MAIL_FROM'), $message['From']['Address']);
    }

    /** RFC 8058: without both headers Gmail/Outlook show no unsubscribe button. */
    public function testRoleMailHasOneClickUnsubscribeHeaders(): void
    {
        $customerId = $this->insertCustomer();
        (new MailService())->send(self::TEST_RECIPIENT, 'Test', 'Header test', '<p>Hej</p>', 'Hej', [], self::ROLE, $customerId);

        $message = $this->fetchOnlyMessageTo(self::TEST_RECIPIENT);
        $headers = $this->fetchHeaders($message['ID']);
        $this->deleteMessage($message['ID']);

        $expectedToken = UnsubscribeToken::sign($customerId, self::ROLE, getenv('MAIL_SECRET_KEY'));
        $expectedUrl = rtrim(getenv('APP_URL'), '/') . '/avregistrera/direkt?id=' . $customerId
            . '&roll=' . self::ROLE . '&token=' . $expectedToken;
        self::assertSame(['<' . $expectedUrl . '>'], $headers['List-Unsubscribe']);
        self::assertSame(['List-Unsubscribe=One-Click'], $headers['List-Unsubscribe-Post']);
    }

    /** Order-less, role-less mail has no unsubscribe target. */
    public function testMailWithoutRoleHasNoUnsubscribeHeader(): void
    {
        (new MailService())->send(self::TEST_RECIPIENT, 'Test', 'No role', '<p>Hej</p>', 'Hej');

        $message = $this->fetchOnlyMessageTo(self::TEST_RECIPIENT);
        $headers = $this->fetchHeaders($message['ID']);
        $this->deleteMessage($message['ID']);

        self::assertArrayNotHasKey('List-Unsubscribe', $headers);
    }

    private function insertCustomer(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Test', self::TEST_RECIPIENT]);
        return (int) $pdo->lastInsertId();
    }

    /** @return array<string, list<string>> */
    private function fetchHeaders(string $messageId): array
    {
        return json_decode(
            (string) file_get_contents($this->mailpitApiUrl('/message/' . $messageId . '/headers')),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }

    private function fetchOnlyMessageTo(string $recipient): array
    {
        $query = http_build_query(['query' => 'to:"' . $recipient . '"']);
        $result = json_decode(
            (string) file_get_contents($this->mailpitApiUrl('/search?' . $query)),
            true,
            flags: JSON_THROW_ON_ERROR
        );
        self::assertCount(1, $result['messages'], 'Leftover test mail in Mailpit? Delete it there.');
        return $result['messages'][0];
    }

    private function deleteMessage(string $messageId): void
    {
        $context = stream_context_create(['http' => [
            'method'  => 'DELETE',
            'header'  => 'Content-Type: application/json',
            'content' => json_encode(['IDs' => [$messageId]], JSON_THROW_ON_ERROR),
        ]]);
        file_get_contents($this->mailpitApiUrl('/messages'), false, $context);
    }

    private function mailpitApiUrl(string $path): string
    {
        return 'http://' . self::MAILPIT_HOST . ':' . self::MAILPIT_API_PORT . '/api/v1' . $path;
    }
}
