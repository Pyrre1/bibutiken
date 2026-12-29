<?php

/**
 * Address given to an anonymized customer: customers.email is NOT NULL UNIQUE, so it must
 * be unique, and .invalid (RFC 2606/6761) can't be registered or resolved, so no one
 * can receive mail sent to it by mistake.
 */
final class AnonymizedEmail
{
    public const DOMAIN = 'anonymiserad.invalid';

    public static function forCustomer(int $customerId): string
    {
        return 'raderad+' . $customerId . '@' . self::DOMAIN;
    }

    public static function isAnonymized(string $email): bool
    {
        return str_ends_with(strtolower(trim($email)), '@' . self::DOMAIN);
    }
}
