<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/Security.php';

final class SecurityCsrfTest extends TestCase
{
    private const CSRF_TOKEN = 'test-csrf-token';

    protected function setUp(): void
    {
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testMatchingTokenIsValid(): void
    {
        self::assertTrue(Security::validateCsrf(self::CSRF_TOKEN));
    }

    /** csrf_token[]=x was a TypeError (500) in every POST handler instead of "Ogiltig begäran". */
    public function testArrayTokenIsInvalid(): void
    {
        self::assertFalse(Security::validateCsrf([self::CSRF_TOKEN]));
    }

    public function testMissingTokenIsInvalid(): void
    {
        self::assertFalse(Security::validateCsrf(null));
    }
}
