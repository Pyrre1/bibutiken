<?php

/**
 * Signs and checks the token in re-subscribe links (order confirmation, unsubscribe page).
 * The link reached the customer's inbox, so clicking it counts as double opt-in.
 *
 * The signed format must never change after go-live (old links would stop working).
 * The "subscribe:" prefix keeps these tokens apart from UnsubscribeToken, which signs
 * the same id and role with the same key (domain separation).
 */
final class SubscribeToken
{
    private const HASH_ALGORITHM = 'sha256';
    private const PURPOSE = 'subscribe';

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
