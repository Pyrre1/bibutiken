<?php

/**
 * Signs and checks the confirmation link the reminder form mails out (double opt-in, 28b).
 * The link carries email, name and expiry itself, so nothing about the person is
 * stored before they confirm.
 *
 * The signed format must never change after go-live (old links would stop working).
 * The "reminder-confirm:" prefix keeps these tokens apart from other links signed
 * with the same key (domain separation). JSON keeps the free-text fields apart:
 * with a ":" separator, "a:b"+"c" and "a"+"b:c" would sign the same bytes.
 */
final class ReminderConfirmToken
{
    private const HASH_ALGORITHM = 'sha256';
    private const PURPOSE = 'reminder-confirm';
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    public static function sign(int $expiresAt, string $email, string $name, string $secretKey): string
    {
        $payload = json_encode([$expiresAt, $email, $name], self::JSON_FLAGS);
        return hash_hmac(self::HASH_ALGORITHM, self::PURPOSE . ':' . $payload, $secretKey);
    }

    /** Signature only, expiry ignored: lets the caller tell a forged link from an expired one. */
    public static function matches(int $expiresAt, string $email, string $name, string $token, string $secretKey): bool
    {
        // hash_equals: constant-time compare, so response timing leaks nothing about the token
        return hash_equals(self::sign($expiresAt, $email, $name, $secretKey), $token);
    }

    public static function isValid(int $expiresAt, string $email, string $name, string $token, string $secretKey, int $now): bool
    {
        return self::matches($expiresAt, $email, $name, $token, $secretKey) && $now <= $expiresAt;
    }
}
