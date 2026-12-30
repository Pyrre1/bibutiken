<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';

/**
 * FIFO prices follow every order change (60), not only stock edits. Two batches:
 * 10 at OLD_PRICE, then 10 at NEW_PRICE. The first order of 10 empties the old one.
 * Needs the local test database. Every test is rolled back.
 */
final class FifoAfterOrderChangeTest extends TestCase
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
        $this->productId = $this->createStockedProduct();
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testNewOrderGetsTheBatchPrice(): void
    {
        $itemId = $this->firstItemId($this->order($this->productId, 2));

        self::assertSame(self::OLD_PRICE_ORE, $this->actualPrice($itemId));
    }

    public function testDeletingAnEarlierOrderMovesLaterOrdersToTheOlderBatch(): void
    {
        $earlierOrderId = $this->order($this->productId, self::BATCH_QUANTITY);
        $laterItemId = $this->firstItemId($this->order($this->productId, 1));
        self::assertSame(self::NEW_PRICE_ORE, $this->actualPrice($laterItemId));

        PreOrder::deleteOrder($earlierOrderId);

        self::assertSame(self::OLD_PRICE_ORE, $this->actualPrice($laterItemId));
    }

    public function testDeletingAnEarlierItemMovesLaterOrdersToTheOlderBatch(): void
    {
        $earlierItemId = $this->firstItemId($this->order($this->productId, self::BATCH_QUANTITY));
        $laterItemId = $this->firstItemId($this->order($this->productId, 1));

        PreOrder::deleteOrderItem($earlierItemId);

        self::assertSame(self::OLD_PRICE_ORE, $this->actualPrice($laterItemId));
    }

    public function testAddedItemGetsTheBatchPriceAndShiftsLaterOrders(): void
    {
        $earlierOrderId = $this->order($this->productId, 5);
        // Test orders share one second; FIFO goes by order time, so make "earlier" true.
        Database::getConnection()->prepare('UPDATE pre_orders SET created_at = ? WHERE id = ?')
            ->execute(['2026-08-01 10:00:00', $earlierOrderId]);
        $laterItemId = $this->firstItemId($this->order($this->productId, 5));
        self::assertSame(self::OLD_PRICE_ORE, $this->actualPrice($laterItemId));

        PreOrder::addOrderItem($earlierOrderId, $this->productId, 5);

        $addedItemId = $this->lastItemId($earlierOrderId);
        self::assertSame(self::OLD_PRICE_ORE, $this->actualPrice($addedItemId));
        self::assertSame(self::NEW_PRICE_ORE, $this->actualPrice($laterItemId));
    }

    public function testQuantityChangeShiftsLaterOrders(): void
    {
        $earlierItemId = $this->firstItemId($this->order($this->productId, 2));
        $laterItemId = $this->firstItemId($this->order($this->productId, 1));

        PreOrder::updateOrderItem($earlierItemId, $this->productId, self::BATCH_QUANTITY);

        self::assertSame(self::NEW_PRICE_ORE, $this->actualPrice($laterItemId));
    }

    public function testProductChangeRecalculatesBothProducts(): void
    {
        $otherProductId = $this->createStockedProduct();
        $earlierItemId = $this->firstItemId($this->order($this->productId, self::BATCH_QUANTITY));
        $laterItemId = $this->firstItemId($this->order($this->productId, 1));

        PreOrder::updateOrderItem($earlierItemId, $otherProductId, 1);

        self::assertSame(self::OLD_PRICE_ORE, $this->actualPrice($laterItemId), 'old product recalculated');
        self::assertSame(self::OLD_PRICE_ORE, $this->actualPrice($earlierItemId), 'new product recalculated');
    }

    private function createStockedProduct(): int
    {
        $productId = Product::createProduct('FIFO-test ' . bin2hex(random_bytes(4)), self::LIST_PRICE_ORE, false);
        PreOrder::addLagersaldo($productId, self::BATCH_QUANTITY, '2026-06-01', self::OLD_PRICE_ORE);
        PreOrder::addLagersaldo($productId, self::BATCH_QUANTITY, '2026-07-01', self::NEW_PRICE_ORE);
        return $productId;
    }

    private function order(int $productId, int $quantity): int
    {
        $order = PreOrder::insertOrder('FIFO Test', 'fifo-test@example.invalid', [[
            'product_id'        => $productId,
            'quantity'          => $quantity,
            'unit_price_ore'    => self::LIST_PRICE_ORE,
            'needs_manual_work' => 0,
        ]]);
        return (int) $order['id'];
    }

    private function firstItemId(int $orderId): int
    {
        return $this->itemId($orderId, 'ASC');
    }

    private function lastItemId(int $orderId): int
    {
        return $this->itemId($orderId, 'DESC');
    }

    private function itemId(int $orderId, string $direction): int
    {
        $stmt = Database::getConnection()->prepare(
            "SELECT id FROM pre_order_items WHERE pre_order_id = ? ORDER BY id $direction LIMIT 1"
        );
        $stmt->execute([$orderId]);
        return (int) $stmt->fetchColumn();
    }

    private function actualPrice(int $itemId): ?int
    {
        $stmt = Database::getConnection()->prepare('SELECT actual_price_ore FROM pre_order_items WHERE id = ?');
        $stmt->execute([$itemId]);
        $price = $stmt->fetchColumn();
        return $price === null ? null : (int) $price;
    }
}
