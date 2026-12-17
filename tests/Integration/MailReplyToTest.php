<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/MailService.php';

/**
 * Sends one mail to the local Mailpit and reads it back through Mailpit's API.
 * Needs the bibdev stack. The mail_log row is rolled back, the Mailpit message deleted.
 */
final class MailReplyToTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const MAILPIT_HOST = 'mailpit';
    private const MAILPIT_API_PORT = 8025;
    private const TEST_RECIPIENT = 'reply-to-test@example.invalid';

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
