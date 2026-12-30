<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminProductController.php';

/**
 * "Svinn" form on /admin/produkter (161). Needs the bibdev stack; rolled back.
 * Separate processes: the admin header uses require_once.
 */
#[RunTestsInSeparateProcesses]
final class StockWriteOffActionTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const DATE = '2026-08-01';

    private int $productId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];
        $this->productId = Product::createProduct('Svinnknapp ' . bin2hex(random_bytes(4)), 10000, false);
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testPageHasWriteOffForm(): void
    {
        $page = $this->runController([]);

        self::assertStringContainsString('name="action" value="write_off_create"', $page);
        self::assertStringContainsString('maxlength="' . PreOrder::WRITE_OFF_REASON_MAX_LENGTH . '"', $page);
    }

    public function testWriteOffWithReasonIsSavedAndListed(): void
    {
        $page = $this->runController($this->writeOff(['wo_reason' => '  Trasig hink ']));

        self::assertStringContainsString('Svinn sparat', $page);
        self::assertStringContainsString('Svinn: Trasig hink', $page);
        self::assertSame([[PreOrder::KIND_WRITE_OFF, 'Trasig hink']], $this->savedRows());
    }

    public function testWriteOffWithoutReasonIsSaved(): void
    {
        $this->runController($this->writeOff(['wo_reason' => '   ']));

        self::assertSame([[PreOrder::KIND_WRITE_OFF, null]], $this->savedRows());
    }

    public function testTooLongReasonIsAFormError(): void
    {
        $reason = str_repeat('å', PreOrder::WRITE_OFF_REASON_MAX_LENGTH + 1);

        $page = $this->runController($this->writeOff(['wo_reason' => $reason]));

        self::assertStringContainsString('Orsak får vara högst ' . PreOrder::WRITE_OFF_REASON_MAX_LENGTH . ' tecken.', $page);
        self::assertSame([], $this->savedRows());
    }

    public function testMissingQuantityIsAFormError(): void
    {
        $page = $this->runController($this->writeOff(['wo_quantity' => '']));

        self::assertStringContainsString('Fyll i produkt, antal och datum för svinn.', $page);
        self::assertSame([], $this->savedRows());
    }

    public function testArrayReasonIsBadRequest(): void
    {
        $this->expectException(BadRequestException::class);
        $this->runController($this->writeOff(['wo_reason' => ['x']]));
    }

    /** @return array<string, mixed> */
    private function writeOff(array $overrides): array
    {
        return $overrides + [
            'action'        => 'write_off_create',
            'csrf_token'    => self::CSRF_TOKEN,
            'wo_product_id' => (string) $this->productId,
            'wo_quantity'   => '2',
            'wo_date'       => self::DATE,
            'wo_reason'     => '',
        ];
    }

    /** @param array<string, mixed> $post */
    private function runController(array $post): string
    {
        $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
        $_GET  = [];
        $_POST = $post;
        ob_start();
        try {
            AdminProductController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }

    /** @return list<array{0: string, 1: ?string}> */
    private function savedRows(): array
    {
        $stmt = Database::getConnection()->prepare('SELECT kind, reason FROM local_sales WHERE product_id = ? ORDER BY id');
        $stmt->execute([$this->productId]);
        return array_map(fn(array $row): array => [$row['kind'], $row['reason']], $stmt->fetchAll());
    }
}
