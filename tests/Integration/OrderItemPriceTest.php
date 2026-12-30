<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';

/**
 * An order line's price (162): set once when the line is made, never changed by an edit,
 * so a later list-price change doesn't rewrite old orders. Needs the local test database.
 * Every test is rolled back.
 */
final class OrderItemPriceTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const ORDER_PRICE_ORE = 10000;
    private const NEW_LIST_PRICE_ORE = 15000;

    private int $productId;
    private int $itemId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $this->productId = $this->product();
        $order = PreOrder::insertOrder('Pris Test', 'item-price@example.invalid', [[
            'product_id'        => $this->productId,
            'quantity'          => 2,
            'unit_price_ore'    => self::ORDER_PRICE_ORE,
            'needs_manual_work' => 0,
        ]]);
        $stmt = Database::getConnection()->prepare('SELECT id FROM pre_order_items WHERE pre_order_id = ?');
        $stmt->execute([(int) $order['id']]);
        $this->itemId = (int) $stmt->fetchColumn();
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testQuantityChangeKeepsPrice(): void
    {
        $this->setListPrice($this->productId, self::NEW_LIST_PRICE_ORE);

        PreOrder::updateOrderItem($this->itemId, $this->productId, 5);

        self::assertSame(self::ORDER_PRICE_ORE, $this->unitPrice());
    }

    public function testProductChangeKeepsPrice(): void
    {
        $otherProductId = $this->product();
        $this->setListPrice($otherProductId, self::NEW_LIST_PRICE_ORE);

        PreOrder::updateOrderItem($this->itemId, $otherProductId, 2);

        self::assertSame(self::ORDER_PRICE_ORE, $this->unitPrice());
    }

    private function product(): int
    {
        return Product::createProduct('Pris ' . bin2hex(random_bytes(4)), self::ORDER_PRICE_ORE, false);
    }

    /** Straight SQL: Product::updateProduct saves a product with orders as a new one (80). */
    private function setListPrice(int $productId, int $priceOre): void
    {
        Database::getConnection()->prepare('UPDATE products SET price_ore = ? WHERE id = ?')
            ->execute([$priceOre, $productId]);
    }

    private function unitPrice(): int
    {
        $stmt = Database::getConnection()->prepare('SELECT unit_price_ore FROM pre_order_items WHERE id = ?');
        $stmt->execute([$this->itemId]);
        return (int) $stmt->fetchColumn();
    }
}
