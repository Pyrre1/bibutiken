<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/AnonymizedEmail.php';

final class AnonymizedEmailTest extends TestCase
{
    /** .invalid is reserved (RFC 2606/6761): no one can register it, it never resolves. */
    public function testAddressUsesReservedTopLevelDomain(): void
    {
        self::assertStringEndsWith('.invalid', AnonymizedEmail::forCustomer(42));
    }

    public function testAddressIsUniquePerCustomer(): void
    {
        self::assertNotSame(AnonymizedEmail::forCustomer(1), AnonymizedEmail::forCustomer(2));
    }

    public function testRecognisesAnonymizedAddressInAnyCase(): void
    {
        self::assertTrue(AnonymizedEmail::isAnonymized(strtoupper(AnonymizedEmail::forCustomer(7))));
    }

    /** Dev and test data use example.invalid and must still reach Mailpit. */
    public function testOtherInvalidAddressesAreNotAnonymized(): void
    {
        self::assertFalse(AnonymizedEmail::isAnonymized('mailflow-1@example.invalid'));
        self::assertFalse(AnonymizedEmail::isAnonymized('anna@' . AnonymizedEmail::DOMAIN . '.example.com'));
    }
}
