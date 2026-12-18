<?php

/**
 * Signs and checks the token in unsubscribe links. One place for both sides:
 * if signer and verifier ever disagree, every link in sent mail breaks silently.
 *
 * The signed format must never change after go-live (old links would stop working).
 * The "unsubscribe:" prefix keeps these tokens apart from anything else the same
 * key might sign later (domain separation); ":" keeps "1"+"2x" apart from "12"+"x".
 */
final class UnsubscribeToken
{
    private const HASH_ALGORITHM = 'sha256';
    private const PURPOSE = 'unsubscribe';

    public static function sign(int $customerId, string $role, string $secretKey): string
    {
        return hash_hmac(self::HASH_ALGORITHM, self::PURPOSE . ':' . $customerId . ':' . $role, $secretKey);
    }

    public static function isValid(int $customerId, string $role, string $token, string $secretKey): bool
    {
        // hash_equals: constant-time compare, so response timing leaks nothing about the token
        return hash_equals(self::sign($customerId, $role, $secretKey), $token);
    }
}
