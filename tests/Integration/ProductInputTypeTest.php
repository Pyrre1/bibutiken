<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminProductController.php';

/**
 * Tampered field types, bad prices/dates/quantities and too-long names in admin products
 * (82, input part). Needs the bibdev stack; rolled back. Separate processes: the admin header
 * uses require_once, and the reorder handler ends in exit.
 */
#[RunTestsInSeparateProcesses]
final class ProductInputTypeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    /** Replaced by the id of the product created in setUp (data providers run before it). */
    private const PRODUCT_PLACEHOLDER = '{product}';
    private const UNKNOWN_ID = '999999999';
    private const TEST_NAME = 'Typtest Foder Åttiotvå';
    private const VALID_DATE = '2026-08-15';

    private int $productId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];
        $this->productId = Product::createProduct(self::TEST_NAME, 9900, false);
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    /** @return array<string, array{array<string, mixed>}> POST */
    public static function tamperedRequests(): array
    {
        $product = self::PRODUCT_PLACEHOLDER;
        return [
            'action as array'            => [['action' => ['create']]],
            // (int) array is 1: this pointed the action at product 1 instead of failing.
            'product_id as array'        => [['action' => 'delete', 'product_id' => ['x']]],
            'name as array'              => [['action' => 'create', 'name' => ['x'], 'price_kr' => '10']],
            // Was saved as 1 kr: (float) str_replace on an array.
            'price_kr as array'          => [['action' => 'create', 'name' => 'x', 'price_kr' => ['99']]],
            'active as array'            => [['action' => 'toggle_active', 'product_id' => $product, 'active' => ['1']]],
            'ordered_ids as string'      => [['action' => 'reorder', 'ordered_ids' => '1']],
            'saldo_product_id as array'  => [self::stockPost(['saldo_product_id' => [$product]])],
            // Was an FK violation (500): the select only offers known products.
            'unknown saldo_product_id'   => [self::stockPost(['saldo_product_id' => self::UNKNOWN_ID])],
            'saldo_quantity as array'    => [self::stockPost(['saldo_quantity' => ['5']])],
            'saldo_date as array'        => [self::stockPost(['saldo_date' => [self::VALID_DATE]])],
            'saldo_price_kr as array'    => [self::stockPost(['saldo_price_kr' => ['50']])],
            'saldo_id as array'          => [['action' => 'lagersaldo_delete', 'saldo_id' => ['1']]],
            'ls_id as array'             => [['action' => 'local_sale_delete', 'ls_id' => ['1']]],
            'ls_product_id as string'    => [self::salesPost(['ls_product_id' => $product])],
            'unknown ls_product_id'      => [self::salesPost(['ls_product_id' => [self::UNKNOWN_ID]])],
            'ls_quantity as string'      => [self::salesPost(['ls_quantity' => '2'])],
            // trim(array) was a TypeError (500).
            'ls_date row as array'       => [self::salesPost(['ls_date' => [[self::VALID_DATE]]])],
        ];
    }

    /** @param array<string, mixed> $post */
    #[DataProvider('tamperedRequests')]
    public function testTamperedFieldIsBadRequest(array $post): void
    {
        $this->expectException(BadRequestException::class);
        $this->runController($post);
    }

    /** @return array<string, array{array<string, mixed>, string}> POST, expected in the form error */
    public static function adminMistakes(): array
    {
        $tooLongName = self::TEST_NAME . str_repeat('å', Product::NAME_MAX_LENGTH);
        $tooMany     = (string) (Product::QUANTITY_MAX + 1);
        return [
            'create price as text'        => [['action' => 'create', 'name' => self::TEST_NAME . ' ny', 'price_kr' => 'abc'], 'pris'],
            // Was saved as 1,23 kr.
            'create price with thousands' => [['action' => 'create', 'name' => self::TEST_NAME . ' ny', 'price_kr' => '1.234,50'], 'pris'],
            // Was a strict-mode error (500).
            'create name too long'        => [['action' => 'create', 'name' => $tooLongName, 'price_kr' => '10'], 'Namn'],
            'update name too long'        => [['action' => 'update', 'product_id' => self::PRODUCT_PLACEHOLDER, 'name' => $tooLongName, 'price_kr' => '10'], 'Namn'],
            'stock price as text'         => [self::stockPost(['saldo_price_kr' => 'abc']), 'lagerpåfyllning'],
            // Was a strict-mode error on DATE (500).
            'stock date not a date'       => [self::stockPost(['saldo_date' => '2026-02-30']), 'lagerpåfyllning'],
            'stock quantity as text'      => [self::stockPost(['saldo_quantity' => 'tio']), 'lagerpåfyllning'],
            // Was an INT overflow (500) for huge numbers.
            'stock quantity too large'    => [self::stockPost(['saldo_quantity' => $tooMany]), 'lagerpåfyllning'],
            'sale date not a date'        => [self::salesPost(['ls_date' => ['15/8']]), 'butiksförsäljning'],
            'sale quantity empty'         => [self::salesPost(['ls_quantity' => ['']]), 'butiksförsäljning'],
            'sale quantity too large'     => [self::salesPost(['ls_quantity' => [$tooMany]]), 'butiksförsäljning'],
        ];
    }

    /** @param array<string, mixed> $post */
    #[DataProvider('adminMistakes')]
    public function testAdminMistakeIsFormErrorAndNothingSaved(array $post, string $expectedInError): void
    {
        $before = $this->snapshot();

        $page = $this->runController($post);

        self::assertMatchesRegularExpression('/class="form-error"><p>[^<]*' . $expectedInError . '/u', $page);
        self::assertSame($before, $this->snapshot());
    }

    /** The row lookup was false: "array offset on false" warning, then a silent no-op. */
    public function testUpdatingMissingProductIsFormError(): void
    {
        $page = $this->runController(['action' => 'update', 'product_id' => self::UNKNOWN_ID, 'name' => 'x', 'price_kr' => '10']);

        self::assertStringContainsString('Produkten finns inte längre', $page);
    }

    /** 80: the stock list then shows today's carried rows under the new name, so say why. */
    public function testRenamingProductWithOrdersSaysStockWasCarried(): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO pre_orders (order_number, customer_id) VALUES (?, NULL)')
            ->execute(['RN-' . bin2hex(random_bytes(4))]);
        $pdo->prepare('INSERT INTO pre_order_items (pre_order_id, product_id, quantity, unit_price_ore) VALUES (?, ?, 1, 9900)')
            ->execute([(int) $pdo->lastInsertId(), $this->productId]);

        $page = $this->runController(['action' => 'update', 'product_id' => self::PRODUCT_PLACEHOLDER, 'name' => self::TEST_NAME . ' ny', 'price_kr' => '99']);

        self::assertStringContainsString('lagret som var kvar fördes över', $page);
    }

    public function testValidStockAndSalesAreSaved(): void
    {
        $this->runController(self::stockPost(['saldo_price_kr' => '125,50']));
        $this->runController(self::salesPost([
            'ls_product_id' => [self::PRODUCT_PLACEHOLDER, self::PRODUCT_PLACEHOLDER],
            'ls_quantity'   => ['2', '3'],
            'ls_date'       => [self::VALID_DATE, self::VALID_DATE],
        ]));

        $pdo   = Database::getConnection();
        $stock = $pdo->prepare('SELECT quantity, restocked_at, calculated_price_ore FROM lagersaldo WHERE product_id = ?');
        $stock->execute([$this->productId]);
        self::assertEquals([['quantity' => 10, 'restocked_at' => self::VALID_DATE, 'calculated_price_ore' => 12550]], $stock->fetchAll(PDO::FETCH_ASSOC));
        $sales = $pdo->prepare('SELECT SUM(quantity) FROM local_sales WHERE product_id = ?');
        $sales->execute([$this->productId]);
        self::assertSame(5, (int) $sales->fetchColumn());
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function stockPost(array $overrides): array
    {
        return $overrides + [
            'action'           => 'lagersaldo_create',
            'saldo_product_id' => self::PRODUCT_PLACEHOLDER,
            'saldo_quantity'   => '10',
            'saldo_date'       => self::VALID_DATE,
            'saldo_price_kr'   => '50',
        ];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function salesPost(array $overrides): array
    {
        return $overrides + [
            'action'        => 'local_sales_create',
            'ls_product_id' => [self::PRODUCT_PLACEHOLDER],
            'ls_quantity'   => ['2'],
            'ls_date'       => [self::VALID_DATE],
        ];
    }

    /** @return array{int, int, int, string} products named like the test, stock rows, sale rows, test product name */
    private function snapshot(): array
    {
        $pdo   = Database::getConnection();
        $count = static function (string $sql, array $params) use ($pdo): int {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return (int) $stmt->fetchColumn();
        };
        $name = $pdo->prepare('SELECT name FROM products WHERE id = ?');
        $name->execute([$this->productId]);
        return [
            $count('SELECT COUNT(*) FROM products WHERE name LIKE ?', [self::TEST_NAME . '%']),
            $count('SELECT COUNT(*) FROM lagersaldo WHERE product_id = ?', [$this->productId]),
            $count('SELECT COUNT(*) FROM local_sales WHERE product_id = ?', [$this->productId]),
            (string) $name->fetchColumn(),
        ];
    }

    /** @param array<string, mixed> $post */
    private function runController(array $post): string
    {
        $productId = (string) $this->productId;
        array_walk_recursive($post, static function (mixed &$value) use ($productId): void {
            if ($value === self::PRODUCT_PLACEHOLDER) {
                $value = $productId;
            }
        });
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET  = [];
        $_POST = $post + ['csrf_token' => self::CSRF_TOKEN];
        ob_start();
        try {
            AdminProductController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
