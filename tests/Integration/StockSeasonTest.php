<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Models/StockSeason.php';

/**
 * "Stäng säsong" (157): what is left becomes the new season's opening stock, so
 * deleting an older order no longer moves stock or later prices.
 * Needs the local test database. Every test is rolled back.
 */
final class StockSeasonTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const BATCH_QUANTITY = 10;
    private const OLD_PRICE_ORE = 10000;
    private const NEW_PRICE_ORE = 12000;
    private const LIST_PRICE_ORE = 11000;

    private int $productId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $this->productId = Product::createProduct('Säsongstest ' . bin2hex(random_bytes(4)), self::LIST_PRICE_ORE, false);
        PreOrder::addLagersaldo($this->productId, self::BATCH_QUANTITY, '2026-06-01', self::OLD_PRICE_ORE);
        PreOrder::addLagersaldo($this->productId, self::BATCH_QUANTITY, '2026-07-01', self::NEW_PRICE_ORE);
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testRemainderBecomesTodaysStockAndSalesAreRemoved(): void
    {
        $this->order(10);
        PreOrder::addLocalSales([['product_id' => $this->productId, 'quantity' => 2, 'sold_at' => '2026-08-01']]);

        StockSeason::close();

        self::assertSame(
            [['quantity' => 8, 'remaining' => 8, 'price_ore' => self::NEW_PRICE_ORE, 'date' => $this->today()]],
            $this->stockRows()
        );
        self::assertSame(0, $this->localSaleCount());
    }

    public function testRemaindersKeepFifoOrderAndEmptyBatchesAreDropped(): void
    {
        $this->order(4);

        StockSeason::close();
        $newItemId = $this->firstItemId($this->order(7));

        self::assertSame([6, 10], array_column($this->stockRowsOldestFirst(), 'quantity'));
        self::assertSame(['price_ore' => null, 'note' => '6 à 100kr / 1 à 120kr'], $this->actualPrice($newItemId));
    }

    public function testDeletingAnOrderFromAClosedSeasonChangesNothing(): void
    {
        $oldOrderId = $this->order(10);
        StockSeason::close();
        $newItemId = $this->firstItemId($this->order(1));

        PreOrder::deleteOrder($oldOrderId);

        self::assertSame(9, $this->stockRows()[0]['remaining']);
        self::assertSame(self::NEW_PRICE_ORE, $this->actualPrice($newItemId)['price_ore']);
    }

    public function testClosedSeasonItemsKeepTheirEstimate(): void
    {
        $oldItemId = $this->firstItemId($this->order(3));

        StockSeason::close();
        PreOrder::recalcProductPrices($this->productId);

        self::assertSame(self::OLD_PRICE_ORE, $this->actualPrice($oldItemId)['price_ore']);
    }

    public function testSummaryCountsWhatCloseWillDo(): void
    {
        $this->order(10);
        PreOrder::addLocalSales([['product_id' => $this->productId, 'quantity' => 1, 'sold_at' => '2026-08-01']]);
        $before = StockSeason::summary();

        $result = StockSeason::close();

        self::assertSame($before, $result);
        self::assertGreaterThanOrEqual(2, $result['batches']);
        self::assertGreaterThanOrEqual(1, $result['sales']);
        self::assertSame(0, StockSeason::summary()['sales']);
    }

    public function testSummaryCountsUnitsLeft(): void
    {
        $before = StockSeason::summary()['units'];

        $this->order(3);

        self::assertSame($before - 3, StockSeason::summary()['units']);
    }

    private function order(int $quantity): int
    {
        $order = PreOrder::insertOrder('Säsong Test', 'season-test@example.invalid', [[
            'product_id'        => $this->productId,
            'quantity'          => $quantity,
            'unit_price_ore'    => self::LIST_PRICE_ORE,
            'needs_manual_work' => 0,
        ]]);
        return (int) $order['id'];
    }

    private function firstItemId(int $orderId): int
    {
        $stmt = Database::getConnection()->prepare('SELECT MIN(id) FROM pre_order_items WHERE pre_order_id = ?');
        $stmt->execute([$orderId]);
        return (int) $stmt->fetchColumn();
    }

    /** @return array{price_ore: ?int, note: ?string} */
    private function actualPrice(int $itemId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT actual_price_ore, actual_price_note FROM pre_order_items WHERE id = ?'
        );
        $stmt->execute([$itemId]);
        $row = $stmt->fetch();
        return [
            'price_ore' => $row['actual_price_ore'] === null ? null : (int) $row['actual_price_ore'],
            'note'      => $row['actual_price_note'],
        ];
    }

    /** @return list<array{quantity: int, remaining: int, price_ore: int, date: string}> newest first */
    private function stockRows(): array
    {
        $rows = [];
        foreach (PreOrder::getLagersaldo() as $row) {
            if ((int) $row['product_id'] !== $this->productId) continue;
            $rows[] = [
                'quantity'  => (int) $row['quantity'],
                'remaining' => (int) $row['remaining'],
                'price_ore' => (int) $row['calculated_price_ore'],
                'date'      => $row['restocked_at'],
            ];
        }
        return $rows;
    }

    private function stockRowsOldestFirst(): array
    {
        return array_reverse($this->stockRows());
    }

    private function localSaleCount(): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM local_sales WHERE product_id = ?');
        $stmt->execute([$this->productId]);
        return (int) $stmt->fetchColumn();
    }

    private function today(): string
    {
        return (string) Database::getConnection()->query('SELECT CURDATE()')->fetchColumn();
    }
}
