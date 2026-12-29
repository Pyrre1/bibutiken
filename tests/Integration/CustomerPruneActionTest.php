<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Controllers/Admin/CustomerController.php';
require_once __DIR__ . '/../../app/Controllers/Admin/DashboardController.php';

/**
 * "Gallra gamla kunder" on /admin/kunder and its count on the dashboard (130). Needs the bibdev stack; rolled back.
 * Separate processes: the admin header uses require_once.
 */
#[RunTestsInSeparateProcesses]
final class CustomerPruneActionTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const LONG_AGO = '2000-08-15 10:00:00';
    private const EMAIL = 'prune-action@example.invalid';

    private int $inactiveCustomerId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];
        $pdo->prepare('INSERT INTO customers (name, email, created_at) VALUES (?, ?, ?)')
            ->execute(['Gallring Test', self::EMAIL, self::LONG_AGO]);
        $this->inactiveCustomerId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testListShowsPruneButton(): void
    {
        $page = $this->runController([]);

        self::assertStringContainsString('Gallra gamla kunder', $page);
        $formPosition  = strpos($page, 'id="gallra"');
        $tablePosition = strpos($page, 'id="customers-table"');
        self::assertNotFalse($formPosition, 'dashboard card links to #gallra');
        self::assertLessThan($tablePosition, $formPosition, 'above the list: no scrolling through every page');
    }

    public function testPrunePostDeletesInactiveCustomer(): void
    {
        $page = $this->runController(['action' => 'prune_inactive', 'csrf_token' => self::CSRF_TOKEN]);

        self::assertFalse($this->customerExists());
        self::assertStringContainsString('gallrade', $page);
    }

    public function testPruneWithBadCsrfDeletesNothing(): void
    {
        $this->runController(['action' => 'prune_inactive', 'csrf_token' => 'wrong']);

        self::assertTrue($this->customerExists());
    }

    public function testDashboardShowsPrunableCount(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        try {
            DashboardController::index();
        } finally {
            $page = (string) ob_get_clean();
        }

        self::assertStringContainsString('href="/admin/kunder#gallra"', $page);
    }

    /** @param array<string, string> $post */
    private function runController(array $post): string
    {
        $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
        $_GET  = [];
        $_POST = $post;
        ob_start();
        try {
            CustomerController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }

    private function customerExists(): bool
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM customers WHERE id = ?');
        $stmt->execute([$this->inactiveCustomerId]);
        return (int) $stmt->fetchColumn() === 1;
    }
}
