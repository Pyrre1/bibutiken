<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Models/PreOrder.php';

/**
 * The IPv4 space is small enough to hash in minutes, so a salt kept in the repo makes
 * the stored hash reversible (35). With a secret key it is not.
 */
final class PreOrderHashIpTest extends TestCase
{
    private const IP = '203.0.113.7';
    private const OTHER_IP = '203.0.113.8';
    private const KEY = 'test-key-a';
    private const OTHER_KEY = 'test-key-b';
    private const STORED_HASH_LENGTH = 64; // preorder_rate_limit.hashed_ip CHAR(64)

    public function testHashDependsOnSecretKey(): void
    {
        self::assertNotSame(PreOrder::hashIp(self::IP, self::KEY), PreOrder::hashIp(self::IP, self::OTHER_KEY));
    }

    public function testSameIpAndKeyGiveSameHash(): void
    {
        self::assertSame(PreOrder::hashIp(self::IP, self::KEY), PreOrder::hashIp(self::IP, self::KEY));
    }

    public function testDifferentIpsGiveDifferentHashes(): void
    {
        self::assertNotSame(PreOrder::hashIp(self::IP, self::KEY), PreOrder::hashIp(self::OTHER_IP, self::KEY));
    }

    public function testFitsStoredColumn(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{' . self::STORED_HASH_LENGTH . '}$/', PreOrder::hashIp(self::IP, self::KEY));
    }
}
