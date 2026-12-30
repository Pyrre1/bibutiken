<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';

/**
 * {varor} in arrival and reminder mail (32): every order line is listed, also two
 * identical ones (admin "lägg till rad" can make them), so the customer sees the full amount.
 * Needs the local test database. Every test is rolled back.
 */
final class MailOrderLinesTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const PRICE_ORE = 10000;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testTwoIdenticalLinesAreBothListed(): void
    {
        $name = 'Mejlrad ' . bin2hex(random_bytes(4));
        $productId = Product::createProduct($name, self::PRICE_ORE, false);
        $line = ['product_id' => $productId, 'quantity' => 2, 'unit_price_ore' => self::PRICE_ORE, 'needs_manual_work' => 0];
        $order = PreOrder::insertOrder('Mejlrad Test', 'mail-lines@example.invalid', [$line, $line]);

        $recipients = PreOrder::getUndeliveredMailRecipientsByIds([(int) $order['id']]);

        self::assertSame("$name × 2 st\n$name × 2 st", $recipients[(int) $order['id']]['vara']);
    }
}
