<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/ReminderConfirmMail.php';
require_once __DIR__ . '/../app/Core/ReminderConfirmToken.php';

final class ReminderConfirmMailTest extends TestCase
{
    private const SECRET_KEY = 'test-key';
    private const APP_URL = 'https://example.invalid';
    private const EMAIL = 'a+b@example.invalid';
    private const NAME = 'Åsa & Test';
    private const EXPIRES_AT = 1767225600;

    public function testPlainTextLinkCarriesAValidToken(): void
    {
        $query = $this->linkQuery($this->build()['plain']);

        self::assertSame(self::EMAIL, $query['epost']);
        self::assertSame(self::NAME, $query['namn']);
        self::assertTrue(ReminderConfirmToken::isValid(
            (int) $query['giltig'], $query['epost'], $query['namn'], $query['token'], self::SECRET_KEY, self::EXPIRES_AT,
        ));
    }

    public function testLinkPointsToConfirmPage(): void
    {
        self::assertStringContainsString(self::APP_URL . '/paminnelse/bekrafta?', $this->build()['plain']);
    }

    /** "&" between query parameters must be &amp; inside the HTML href. */
    public function testHtmlLinkIsEscaped(): void
    {
        $mail = $this->build();
        $url  = $this->linkUrl($mail['plain']);

        self::assertStringContainsString('href="' . htmlspecialchars($url) . '"', $mail['html']);
    }

    /** The name goes in through MailService's {namn} substitution, which escapes it for HTML. */
    public function testGreetingUsesNamePlaceholder(): void
    {
        $mail = $this->build();

        self::assertStringContainsString('{namn}', $mail['plain']);
        self::assertStringContainsString('{namn}', $mail['html']);
    }

    /** @return array{subject: string, html: string, plain: string} */
    private function build(): array
    {
        return ReminderConfirmMail::build(self::EMAIL, self::NAME, self::EXPIRES_AT, self::APP_URL, self::SECRET_KEY);
    }

    private function linkUrl(string $plain): string
    {
        self::assertSame(1, preg_match('~https://\S+/paminnelse/bekrafta\?\S+~', $plain, $match));
        return $match[0];
    }

    /** @return array<string, string> */
    private function linkQuery(string $plain): array
    {
        parse_str((string) parse_url($this->linkUrl($plain), PHP_URL_QUERY), $query);
        return $query;
    }
}
