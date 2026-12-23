<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Models/HoursPlan.php';

/** Needs the local test database. Every test is rolled back. */
final class DatabaseTransactionTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const TEST_SETTING_KEY = 'transaction_test';
    private const TEST_EMAIL = 'transaction-test@example.com';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testKeepsNestedWorkAndReturnsItsResult(): void
    {
        $result = Database::transaction(function (PDO $pdo): string {
            $this->insertSetting($pdo);
            return 'done';
        });

        self::assertSame('done', $result);
        self::assertTrue($this->settingExists());
        self::assertTrue(Database::getConnection()->inTransaction());
    }

    public function testRollsBackOnlyTheNestedWorkWhenItThrows(): void
    {
        try {
            Database::transaction(function (PDO $pdo): void {
                $this->insertSetting($pdo);
                throw new RuntimeException('fail inside nested transaction');
            });
            self::fail('Exception was swallowed');
        } catch (RuntimeException $e) {
            self::assertSame('fail inside nested transaction', $e->getMessage());
        }

        self::assertFalse($this->settingExists());
        self::assertTrue(Database::getConnection()->inTransaction(), 'Outer transaction must stay open');
    }

    /** The order happy path opens its own transaction; it must run inside the test's rollback. */
    public function testSavesAnOrderInsideAnOuterTransaction(): void
    {
        $pdo = Database::getConnection();
        $pdo->exec("INSERT INTO products (name) VALUES ('Transaktionstest')");
        $productId = (int) $pdo->lastInsertId();

        $order = PreOrder::insertOrder('Test Testsson', self::TEST_EMAIL, [
            ['product_id' => $productId, 'quantity' => 2, 'unit_price_ore' => 12500],
        ]);

        $stmt = $pdo->prepare('SELECT quantity FROM pre_order_items WHERE pre_order_id = ?');
        $stmt->execute([$order['id']]);
        self::assertSame([2], array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    public function testSavesHoursPlanDaysInsideAnOuterTransaction(): void
    {
        $planId = HoursPlan::createWeekSpecific(1, 2099, []);

        HoursPlan::saveDays($planId, [
            ['day_of_week' => 1, 'open_time' => '10:00', 'close_time' => '18:00', 'closed' => false],
        ]);

        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM hours_plan_days WHERE plan_id = ?');
        $stmt->execute([$planId]);
        self::assertSame(1, (int) $stmt->fetchColumn());
    }

    private function insertSetting(PDO $pdo): void
    {
        $pdo->prepare("INSERT INTO settings (`key`, value) VALUES (?, '1')")->execute([self::TEST_SETTING_KEY]);
    }

    private function settingExists(): bool
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM settings WHERE `key` = ?');
        $stmt->execute([self::TEST_SETTING_KEY]);
        return (int) $stmt->fetchColumn() === 1;
    }
}
