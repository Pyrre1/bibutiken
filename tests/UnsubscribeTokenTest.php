<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/UnsubscribeToken.php';

final class UnsubscribeTokenTest extends TestCase
{
    private const SECRET_KEY = 'test-key';
    private const CUSTOMER_ID = 42;
    private const ROLE = 'vinterfoder';

    /**
     * Pins the signed byte format. Computed outside PHP:
     * printf 'unsubscribe:42:vinterfoder' | openssl dgst -sha256 -hmac test-key
     * If this fails, every unsubscribe link already sent is broken.
     */
    public function testSignMatchesKnownToken(): void
    {
        self::assertSame(
            '0806e5afb2acfa8727cf0520fad392e41e8c0c554b4ee0b3cdc4321b66538db7',
            UnsubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, self::SECRET_KEY),
        );
    }

    public function testSeparatorKeepsIdAndRoleApart(): void
    {
        self::assertNotSame(
            UnsubscribeToken::sign(1, '2x', self::SECRET_KEY),
            UnsubscribeToken::sign(12, 'x', self::SECRET_KEY),
        );
    }

    public function testAcceptsOwnToken(): void
    {
        $token = UnsubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, self::SECRET_KEY);

        self::assertTrue(UnsubscribeToken::isValid(self::CUSTOMER_ID, self::ROLE, $token, self::SECRET_KEY));
    }

    public function testRejectsTokenForOtherCustomer(): void
    {
        $token = UnsubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, self::SECRET_KEY);

        self::assertFalse(UnsubscribeToken::isValid(self::CUSTOMER_ID + 1, self::ROLE, $token, self::SECRET_KEY));
    }

    public function testRejectsTokenForOtherRole(): void
    {
        $token = UnsubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, self::SECRET_KEY);

        self::assertFalse(UnsubscribeToken::isValid(self::CUSTOMER_ID, 'nyhetsbrev', $token, self::SECRET_KEY));
    }

    public function testRejectsTokenSignedWithOtherKey(): void
    {
        $token = UnsubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, 'other-key');

        self::assertFalse(UnsubscribeToken::isValid(self::CUSTOMER_ID, self::ROLE, $token, self::SECRET_KEY));
    }

    public function testRejectsMalformedToken(): void
    {
        self::assertFalse(UnsubscribeToken::isValid(self::CUSTOMER_ID, self::ROLE, 'wrong', self::SECRET_KEY));
    }
}
