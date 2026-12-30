<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminProductController.php';

/**
 * Stock and shop-sale selects (84): a product hidden from new orders can still be on
 * the shelf, so it is listed, marked "(dold)". Needs the bibdev stack; rolled back.
 * Separate processes: the admin header uses require_once.
 */
#[RunTestsInSeparateProcesses]
final class ProductStockSelectTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const PRICE_ORE = 10000;
    /** The stock, shop-sale and write-off (161) selects. */
    private const SELECTS_WITH_PRODUCTS = 3;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = ['csrf_token' => 'test-csrf-token', 'admin_id' => 1];
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testHiddenProductIsListedAsHidden(): void
    {
        $name = 'Dold vara ' . bin2hex(random_bytes(4));
        $productId = Product::createProduct($name, self::PRICE_ORE, false);
        Product::setProductActive($productId, false);

        $page = $this->renderPage();

        $option = '<option value="' . $productId . '">' . $name . ' (dold)</option>';
        self::assertSame(self::SELECTS_WITH_PRODUCTS, substr_count($page, $option));
    }

    public function testActiveProductIsListedWithoutMark(): void
    {
        $name = 'Aktiv vara ' . bin2hex(random_bytes(4));
        $productId = Product::createProduct($name, self::PRICE_ORE, false);

        $page = $this->renderPage();

        $option = '<option value="' . $productId . '">' . $name . '</option>';
        self::assertSame(self::SELECTS_WITH_PRODUCTS, substr_count($page, $option));
    }

    private function renderPage(): string
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = $_POST = [];
        ob_start();
        try {
            AdminProductController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
