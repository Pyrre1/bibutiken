<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';

/**
 * "Kvar" on the stock list (34) must match the FIFO that sets prices: each sale
 * uses the oldest batch first and is counted once, not against every later batch.
 * Needs the local test database. Every test is rolled back.
 */
final class StockRemainingTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const BATCH_QUANTITY = 10;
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

    public function testSaleIsTakenFromTheOldestBatchOnly(): void
    {
        $productId = Product::createProduct('Lagertest ' . bin2hex(random_bytes(4)), self::PRICE_ORE, false);
        $olderBatchId = PreOrder::addLagersaldo($productId, self::BATCH_QUANTITY, '2026-06-01', self::PRICE_ORE);
        $newerBatchId = PreOrder::addLagersaldo($productId, self::BATCH_QUANTITY, '2026-07-01', self::PRICE_ORE);
        PreOrder::addLocalSales([['product_id' => $productId, 'quantity' => 3, 'sold_at' => '2026-08-01']]);

        $remaining = $this->remainingByBatch($productId);

        self::assertSame(7, $remaining[$olderBatchId]);
        self::assertSame(self::BATCH_QUANTITY, $remaining[$newerBatchId]);
    }

    public function testSaleLargerThanTheOldestBatchContinuesInTheNext(): void
    {
        $productId = Product::createProduct('Lagertest ' . bin2hex(random_bytes(4)), self::PRICE_ORE, false);
        $olderBatchId = PreOrder::addLagersaldo($productId, self::BATCH_QUANTITY, '2026-06-01', self::PRICE_ORE);
        $newerBatchId = PreOrder::addLagersaldo($productId, self::BATCH_QUANTITY, '2026-07-01', self::PRICE_ORE);
        PreOrder::addLocalSales([['product_id' => $productId, 'quantity' => 13, 'sold_at' => '2026-05-01']]);

        $remaining = $this->remainingByBatch($productId);

        self::assertSame(0, $remaining[$olderBatchId]);
        self::assertSame(7, $remaining[$newerBatchId]);
    }

    /** @return array<int, int> batch id => remaining */
    private function remainingByBatch(int $productId): array
    {
        $remaining = [];
        foreach (PreOrder::getLagersaldo() as $row) {
            if ((int) $row['product_id'] === $productId) {
                $remaining[(int) $row['id']] = (int) $row['remaining'];
            }
        }
        return $remaining;
    }
}
