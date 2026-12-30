<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';

/**
 * Deleting a product (81): stock and shop-sale rows are history like orders, so the
 * product is deprecated instead of hitting the foreign key (a 500 before).
 * Needs the local test database. Every test is rolled back.
 */
final class ProductDeleteTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const PRICE_ORE = 10000;

    private int $productId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $this->productId = Product::createProduct('Raderingstest ' . bin2hex(random_bytes(4)), self::PRICE_ORE, false);
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testProductWithStockIsDeprecated(): void
    {
        PreOrder::addLagersaldo($this->productId, 5, '2026-06-01', self::PRICE_ORE);

        self::assertSame('deprecated', Product::deleteOrDeprecateProduct($this->productId));
        self::assertSame(1, $this->deprecatedFlag());
    }

    public function testProductWithShopSalesIsDeprecated(): void
    {
        PreOrder::addLocalSales([['product_id' => $this->productId, 'quantity' => 1, 'sold_at' => '2026-08-01']]);

        self::assertSame('deprecated', Product::deleteOrDeprecateProduct($this->productId));
        self::assertSame(1, $this->deprecatedFlag());
    }

    public function testProductWithoutHistoryIsDeleted(): void
    {
        self::assertSame('deleted', Product::deleteOrDeprecateProduct($this->productId));
        self::assertNull($this->deprecatedFlag());
    }

    private function deprecatedFlag(): ?int
    {
        $stmt = Database::getConnection()->prepare('SELECT deprecated FROM products WHERE id = ?');
        $stmt->execute([$this->productId]);
        $flag = $stmt->fetchColumn();
        return $flag === false ? null : (int) $flag;
    }
}
