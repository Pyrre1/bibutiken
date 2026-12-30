<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';

/**
 * Write-offs ("Svinn", 161): units leave stock without a sale, FIFO takes them like a
 * shop sale. Needs the local test database. Every test is rolled back.
 */
final class StockWriteOffTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const BATCH_QUANTITY = 10;
    private const PRICE_ORE = 10000;
    private const DATE = '2026-08-01';

    private int $productId;
    private int $batchId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $this->productId = Product::createProduct('Svinntest ' . bin2hex(random_bytes(4)), self::PRICE_ORE, false);
        $this->batchId = PreOrder::addLagersaldo($this->productId, self::BATCH_QUANTITY, '2026-06-01', self::PRICE_ORE);
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testWriteOffLowersStockLeft(): void
    {
        PreOrder::addWriteOff($this->productId, 3, self::DATE, 'Trasig');

        self::assertSame(self::BATCH_QUANTITY - 3, $this->remaining());
    }

    public function testWriteOffIsListedWithKindAndReason(): void
    {
        PreOrder::addWriteOff($this->productId, 2, self::DATE, 'Tappad');
        PreOrder::addLocalSales([['product_id' => $this->productId, 'quantity' => 1, 'sold_at' => self::DATE]]);

        $rows = $this->localSaleRows();

        self::assertSame(
            [[PreOrder::KIND_WRITE_OFF, 'Tappad'], [PreOrder::KIND_SALE, null]],
            array_map(fn(array $row): array => [$row['kind'], $row['reason']], $rows)
        );
    }

    public function testEmptyReasonIsStoredAsNull(): void
    {
        PreOrder::addWriteOff($this->productId, 1, self::DATE, null);

        self::assertNull($this->localSaleRows()[0]['reason']);
    }

    private function remaining(): int
    {
        foreach (PreOrder::getLagersaldo() as $batch) {
            if ((int) $batch['id'] === $this->batchId) {
                return (int) $batch['remaining'];
            }
        }
        self::fail('Batch not listed');
    }

    /** This product's rows from the shop-sale list, oldest first. */
    private function localSaleRows(): array
    {
        $rows = array_filter(
            PreOrder::getLocalSales(),
            fn(array $row): bool => (int) $row['product_id'] === $this->productId
        );
        return array_reverse(array_values($rows));
    }
}
