<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Models/StockSeason.php';

/**
 * Renaming a product with orders (80) makes a new product. What is left of the old
 * product's stock carries over to it; old orders keep their batches and estimates.
 * Needs the local test database. Every test is rolled back.
 */
final class ProductRenameStockTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const BATCH_QUANTITY = 10;
    private const OLD_PRICE_ORE = 10000;
    private const NEW_PRICE_ORE = 12000;
    private const LIST_PRICE_ORE = 11000;

    private int $productId;
    private int $oldItemId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $this->productId = Product::createProduct($this->uniqueName(), self::LIST_PRICE_ORE, false);
        PreOrder::addLagersaldo($this->productId, self::BATCH_QUANTITY, '2026-06-01', self::OLD_PRICE_ORE);
        PreOrder::addLagersaldo($this->productId, self::BATCH_QUANTITY, '2026-07-01', self::NEW_PRICE_ORE);
        $this->oldItemId = $this->orderItem($this->productId, 4);
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testRemainingStockCarriesOverToTheRenamedProduct(): void
    {
        $newProductId = Product::updateProduct($this->productId, $this->uniqueName(), self::LIST_PRICE_ORE, false);

        self::assertNotSame($this->productId, $newProductId);
        self::assertSame([[6, self::OLD_PRICE_ORE], [10, self::NEW_PRICE_ORE]], $this->stockOldestFirst($newProductId));
        self::assertSame([], $this->stockOldestFirst($this->productId), 'old product no longer on the stock list');
    }

    public function testNewOrderUsesTheCarriedStockAndOldOrderKeepsItsEstimate(): void
    {
        $newProductId = Product::updateProduct($this->productId, $this->uniqueName(), self::LIST_PRICE_ORE, false);

        $newItemId = $this->orderItem($newProductId, 7);

        self::assertSame(self::OLD_PRICE_ORE, $this->actualPrice($this->oldItemId));
        self::assertNull($this->actualPrice($newItemId), 'split over the two carried rows');
        self::assertSame([[0, self::OLD_PRICE_ORE], [9, self::NEW_PRICE_ORE]], $this->remainingOldestFirst($newProductId));
    }

    public function testSeasonCloseDoesNotCarryTheOldProductAgain(): void
    {
        $newProductId = Product::updateProduct($this->productId, $this->uniqueName(), self::LIST_PRICE_ORE, false);

        StockSeason::close();

        self::assertSame(0, $this->batchCount($this->productId));
        self::assertSame([[6, self::OLD_PRICE_ORE], [10, self::NEW_PRICE_ORE]], $this->stockOldestFirst($newProductId));
    }

    public function testPriceOnlyEditKeepsTheProductAndItsStock(): void
    {
        $name = (string) Database::getConnection()->query("SELECT name FROM products WHERE id = {$this->productId}")->fetchColumn();

        $productId = Product::updateProduct($this->productId, $name, self::LIST_PRICE_ORE + 100, false);

        self::assertSame($this->productId, $productId);
        self::assertSame(2, $this->batchCount($this->productId));
    }

    public function testUnknownProductThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Product::updateProduct(PHP_INT_MAX, $this->uniqueName(), self::LIST_PRICE_ORE, false);
    }

    private function uniqueName(): string
    {
        return 'Namnbyte ' . bin2hex(random_bytes(4));
    }

    private function orderItem(int $productId, int $quantity): int
    {
        $order = PreOrder::insertOrder('Namnbyte Test', 'rename-test@example.invalid', [[
            'product_id'        => $productId,
            'quantity'          => $quantity,
            'unit_price_ore'    => self::LIST_PRICE_ORE,
            'needs_manual_work' => 0,
        ]]);
        $stmt = Database::getConnection()->prepare('SELECT MIN(id) FROM pre_order_items WHERE pre_order_id = ?');
        $stmt->execute([$order['id']]);
        return (int) $stmt->fetchColumn();
    }

    private function actualPrice(int $itemId): ?int
    {
        $stmt = Database::getConnection()->prepare('SELECT actual_price_ore FROM pre_order_items WHERE id = ?');
        $stmt->execute([$itemId]);
        $price = $stmt->fetchColumn();
        return $price === null ? null : (int) $price;
    }

    /** @return list<array{int, int}> [quantity, price] per row on the stock list */
    private function stockOldestFirst(int $productId): array
    {
        return $this->stockColumns($productId, 'quantity');
    }

    /** @return list<array{int, int}> [remaining, price] per row on the stock list */
    private function remainingOldestFirst(int $productId): array
    {
        return $this->stockColumns($productId, 'remaining');
    }

    private function stockColumns(int $productId, string $amountColumn): array
    {
        $rows = [];
        foreach (array_reverse(PreOrder::getLagersaldo()) as $row) {
            if ((int) $row['product_id'] === $productId) {
                $rows[] = [(int) $row[$amountColumn], (int) $row['calculated_price_ore']];
            }
        }
        return $rows;
    }

    private function batchCount(int $productId): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM lagersaldo WHERE product_id = ?');
        $stmt->execute([$productId]);
        return (int) $stmt->fetchColumn();
    }
}
