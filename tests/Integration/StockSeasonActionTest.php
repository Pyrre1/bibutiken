<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminProductController.php';

/**
 * "Stäng säsong" button on /admin/produkter (157). Needs the bibdev stack; rolled back.
 * Separate processes: the admin header uses require_once.
 */
#[RunTestsInSeparateProcesses]
final class StockSeasonActionTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const PRICE_ORE = 10000;

    private int $productId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];
        $pdo->prepare('INSERT INTO products (name, price_ore, needs_manual_work, active, sort_order, deprecated) VALUES (?, ?, 0, 1, 0, 0)')
            ->execute(['Säsongsknapp ' . bin2hex(random_bytes(4)), self::PRICE_ORE]);
        $this->productId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO local_sales (product_id, quantity, sold_at) VALUES (?, 1, ?)')
            ->execute([$this->productId, '2026-08-01']);
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testPageShowsCloseButtonWithCounts(): void
    {
        $page = $this->runController([]);

        self::assertStringContainsString('Stäng säsong', $page);
        self::assertStringContainsString('name="action" value="season_close"', $page);
        // 163: says stock is carried over, not how many rows are deleted
        self::assertStringContainsString('förs över som ingående lager med dagens datum', $page);
        self::assertStringNotContainsString('med det som är kvar sparas', $page);
    }

    public function testClosePostRemovesShopSales(): void
    {
        $page = $this->runController(['action' => 'season_close', 'csrf_token' => self::CSRF_TOKEN]);

        self::assertSame(0, $this->localSaleCount());
        self::assertStringContainsString('Säsongen är stängd', $page);
        self::assertStringContainsString('fördes över som ingående lager', $page);
    }

    public function testCloseWithBadCsrfChangesNothing(): void
    {
        $this->runController(['action' => 'season_close', 'csrf_token' => 'wrong']);

        self::assertSame(1, $this->localSaleCount());
    }

    /** @param array<string, string> $post */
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

    private function localSaleCount(): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM local_sales WHERE product_id = ?');
        $stmt->execute([$this->productId]);
        return (int) $stmt->fetchColumn();
    }
}
