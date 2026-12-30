<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';

/**
 * Editing an order line (33): a quantity change keeps the manual-work status; only a
 * new product starts over. Needs the local test database. Every test is rolled back.
 */
final class OrderItemManualStatusTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const PRICE_ORE = 10000;
    private const DONE = 'fardig';
    private const NOT_DONE = 'ej_behandlad';

    private int $manualProductId;
    private int $orderId;
    private int $itemId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $this->manualProductId = $this->manualProduct();
        $order = PreOrder::insertOrder('Manuell Test', 'manual-status@example.invalid', [[
            'product_id'        => $this->manualProductId,
            'quantity'          => 2,
            'unit_price_ore'    => self::PRICE_ORE,
            'needs_manual_work' => 1,
        ]]);
        $this->orderId = (int) $order['id'];
        $stmt = Database::getConnection()->prepare('SELECT id FROM pre_order_items WHERE pre_order_id = ?');
        $stmt->execute([$this->orderId]);
        $this->itemId = (int) $stmt->fetchColumn();
        PreOrder::setManualWorkStatus($this->itemId, self::DONE);
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testQuantityChangeKeepsFinishedStatus(): void
    {
        PreOrder::updateOrderItem($this->itemId, $this->manualProductId, 5);

        self::assertSame(self::DONE, $this->manualStatus());
        self::assertSame(5, $this->quantity());
        self::assertSame(0, $this->orderHasManualWork());
    }

    public function testNewProductStartsOver(): void
    {
        PreOrder::updateOrderItem($this->itemId, $this->manualProduct(), 2);

        self::assertSame(self::NOT_DONE, $this->manualStatus());
        self::assertSame(1, $this->orderHasManualWork());
    }

    private function manualProduct(): int
    {
        return Product::createProduct('Manuell ' . bin2hex(random_bytes(4)), self::PRICE_ORE, true);
    }

    private function manualStatus(): string
    {
        return (string) $this->itemColumn('manual_work_status');
    }

    private function quantity(): int
    {
        return (int) $this->itemColumn('quantity');
    }

    private function itemColumn(string $column): mixed
    {
        $stmt = Database::getConnection()->prepare("SELECT $column FROM pre_order_items WHERE id = ?");
        $stmt->execute([$this->itemId]);
        return $stmt->fetchColumn();
    }

    private function orderHasManualWork(): int
    {
        $stmt = Database::getConnection()->prepare('SELECT has_manual_work FROM pre_orders WHERE id = ?');
        $stmt->execute([$this->orderId]);
        return (int) $stmt->fetchColumn();
    }
}
