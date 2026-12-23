<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/SubscribeToken.php';
require_once __DIR__ . '/../app/Core/UnsubscribeToken.php';

final class SubscribeTokenTest extends TestCase
{
    private const SECRET_KEY = 'test-key';
    private const CUSTOMER_ID = 42;
    private const ROLE = 'vinterfoder';

    /**
     * Pins the signed byte format. Computed outside PHP:
     * printf 'subscribe:42:vinterfoder' | openssl dgst -sha256 -hmac test-key
     * If this fails, every re-subscribe link already sent is broken.
     */
    public function testSignMatchesKnownToken(): void
    {
        self::assertSame(
            'fe801a51a7a8016456d4c0f521c297f556f881030f1143bcf800388e6d1340d8',
            SubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, self::SECRET_KEY),
        );
    }

    /** Domain separation: an unsubscribe link must not work as a subscribe link, and back. */
    public function testDiffersFromUnsubscribeToken(): void
    {
        $unsubscribeToken = UnsubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, self::SECRET_KEY);

        self::assertFalse(SubscribeToken::isValid(self::CUSTOMER_ID, self::ROLE, $unsubscribeToken, self::SECRET_KEY));
    }

    public function testAcceptsOwnToken(): void
    {
        $token = SubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, self::SECRET_KEY);

        self::assertTrue(SubscribeToken::isValid(self::CUSTOMER_ID, self::ROLE, $token, self::SECRET_KEY));
    }

    public function testRejectsTokenForOtherCustomer(): void
    {
        $token = SubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, self::SECRET_KEY);

        self::assertFalse(SubscribeToken::isValid(self::CUSTOMER_ID + 1, self::ROLE, $token, self::SECRET_KEY));
    }

    public function testRejectsTokenForOtherRole(): void
    {
        $token = SubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, self::SECRET_KEY);

        self::assertFalse(SubscribeToken::isValid(self::CUSTOMER_ID, 'nyhetsbrev', $token, self::SECRET_KEY));
    }

    public function testRejectsTokenSignedWithOtherKey(): void
    {
        $token = SubscribeToken::sign(self::CUSTOMER_ID, self::ROLE, 'other-key');

        self::assertFalse(SubscribeToken::isValid(self::CUSTOMER_ID, self::ROLE, $token, self::SECRET_KEY));
    }
}
