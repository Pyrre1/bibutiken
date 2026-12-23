<?php

/**
 * Reads and deletes test mail through the Mailpit API (dev stack only).
 * Copies of these helpers still live in PreOrderCustomerInputTest and MailReplyToTest.
 */
trait MailpitClient
{
    private static string $mailpitApiBase = 'http://mailpit:8025/api/v1';

    /** @return list<array<string, mixed>> Message summaries, newest first. */
    private function messagesTo(string $recipient): array
    {
        $query = http_build_query(['query' => 'to:"' . $recipient . '"']);
        return $this->mailpitJson('/search?' . $query)['messages'];
    }

    private function messageText(string $messageId): string
    {
        return (string) $this->mailpitJson('/message/' . $messageId)['Text'];
    }

    private function deleteMessagesTo(string $recipient): void
    {
        $query = http_build_query(['query' => 'to:"' . $recipient . '"']);
        $context = stream_context_create(['http' => ['method' => 'DELETE']]);
        file_get_contents(self::$mailpitApiBase . '/search?' . $query, false, $context);
    }

    /** @return array<string, mixed> */
    private function mailpitJson(string $path): array
    {
        return json_decode((string) file_get_contents(self::$mailpitApiBase . $path), true, flags: JSON_THROW_ON_ERROR);
    }
}
