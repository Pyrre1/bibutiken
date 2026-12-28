<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/ReminderConfirmToken.php';

final class ReminderConfirmTokenTest extends TestCase
{
    private const SECRET_KEY = 'test-key';
    private const EXPIRES_AT = 1767225600;
    private const EMAIL = 'a@example.invalid';
    private const NAME = 'Åsa Test';
    private const BEFORE_EXPIRY = self::EXPIRES_AT - 1;

    /**
     * Pins the signed byte format. Computed outside PHP:
     * printf '%s' 'reminder-confirm:[1767225600,"a@example.invalid","Åsa Test"]' | openssl dgst -sha256 -hmac test-key
     * If this fails, every confirmation link already sent is broken.
     */
    public function testSignMatchesKnownToken(): void
    {
        self::assertSame(
            '7893ecb88de51fe769c89b00576d29012859c0823de8dedecc99b33f43f1e200',
            ReminderConfirmToken::sign(self::EXPIRES_AT, self::EMAIL, self::NAME, self::SECRET_KEY),
        );
    }

    /** Name and email are free text: a ":" separator would make "a:b"+"c" equal "a"+"b:c". */
    public function testFieldsCannotBleedIntoEachOther(): void
    {
        self::assertNotSame(
            ReminderConfirmToken::sign(self::EXPIRES_AT, 'x@example.invalid', 'a:b', self::SECRET_KEY),
            ReminderConfirmToken::sign(self::EXPIRES_AT, 'x@example.invalid:a', 'b', self::SECRET_KEY),
        );
    }

    public function testAcceptsOwnTokenBeforeExpiry(): void
    {
        self::assertTrue($this->isValid(self::EXPIRES_AT, self::EMAIL, self::NAME, self::BEFORE_EXPIRY));
    }

    public function testRejectsExpiredToken(): void
    {
        self::assertFalse($this->isValid(self::EXPIRES_AT, self::EMAIL, self::NAME, self::EXPIRES_AT + 1));
    }

    /** Pushing the date forward in the URL must break the signature. */
    public function testRejectsChangedExpiry(): void
    {
        self::assertFalse($this->isValid(self::EXPIRES_AT + 86400, self::EMAIL, self::NAME, self::BEFORE_EXPIRY));
    }

    public function testRejectsChangedEmail(): void
    {
        self::assertFalse($this->isValid(self::EXPIRES_AT, 'b@example.invalid', self::NAME, self::BEFORE_EXPIRY));
    }

    public function testRejectsChangedName(): void
    {
        self::assertFalse($this->isValid(self::EXPIRES_AT, self::EMAIL, 'Someone Else', self::BEFORE_EXPIRY));
    }

    private function isValid(int $expiresAt, string $email, string $name, int $now): bool
    {
        $token = ReminderConfirmToken::sign(self::EXPIRES_AT, self::EMAIL, self::NAME, self::SECRET_KEY);
        return ReminderConfirmToken::isValid($expiresAt, $email, $name, $token, self::SECRET_KEY, $now);
    }
}
