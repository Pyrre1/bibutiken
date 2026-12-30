<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Product.php';
require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminOrderController.php';

/**
 * CSV export of unpicked orders (61): "Mejlstatus" shows mails sent, not exports,
 * and the export (a GET) writes nothing. Needs the bibdev stack; rolled back.
 */
final class OrderCsvExportTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const ORDER_NUMBER = 'CSV-EXPORT-TEST-1';
    private const EMAIL = 'csv-export-test@example.invalid';
    private const CSV_SEPARATOR = ';';
    private const STATUS_COLUMN = 4;
    private const ORDER_NUMBER_COLUMN = 2;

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

    public function testRepeatedExportWithoutMailShowsNoStatus(): void
    {
        $this->createUnpickedOrder();

        $this->exportUnpicked();
        $csv = $this->exportUnpicked();

        self::assertSame('', $this->statusOfTestOrder($csv));
    }

    public function testExportShowsRemindersSent(): void
    {
        $orderId = $this->createUnpickedOrder();
        Database::getConnection()->prepare(
            "UPDATE pre_orders SET info_sent_at = '2026-08-12 09:00:00',
                paminnelse_sent_at = '2026-08-20 09:00:00', reminders_count = 2 WHERE id = ?"
        )->execute([$orderId]);

        $csv = $this->exportUnpicked();

        self::assertSame('Påminnelse ×2 (senast 2026-08-20)', $this->statusOfTestOrder($csv));
    }

    public function testExportWritesNothing(): void
    {
        $this->createUnpickedOrder();
        $before = $this->exportRowCount();

        $this->exportUnpicked();

        self::assertSame($before, $this->exportRowCount());
    }

    /** 161: a write-off is labelled "Svinn" in the stock timeline, with no price. */
    public function testWriteOffRowIsLabelledSvinn(): void
    {
        $this->createUnpickedOrder();
        $productId = Product::createProduct('Csv Svinn ' . bin2hex(random_bytes(4)), 10000, false);
        PreOrder::addLagersaldo($productId, 10, '2026-06-01', 10000);
        PreOrder::addWriteOff($productId, 2, '2026-06-02', 'Trasig');

        $csv = $this->exportUnpicked();

        $writeOffLines = array_values(array_filter(
            explode("\n", $csv),
            fn(string $line): bool => str_starts_with($line, '2026-06-02;')
        ));
        self::assertCount(1, $writeOffLines);
        self::assertStringContainsString(';Svinn;', $writeOffLines[0]);
        self::assertStringContainsString('2 st (svinn)', $writeOffLines[0]);
        self::assertStringNotContainsString('kr', $writeOffLines[0]);
    }

    private function createUnpickedOrder(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Csv Test', self::EMAIL]);
        $pdo->prepare('INSERT INTO pre_orders (order_number, customer_id) VALUES (?, ?)')
            ->execute([self::ORDER_NUMBER, (int) $pdo->lastInsertId()]);
        return (int) $pdo->lastInsertId();
    }

    private function exportUnpicked(): string
    {
        $out = fopen('php://memory', 'w+');
        AdminOrderController::writeOrdersCsv($out, 'unpicked');
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    private function statusOfTestOrder(string $csv): string
    {
        foreach (explode("\n", $csv) as $line) {
            $cols = str_getcsv($line, self::CSV_SEPARATOR, '"', '');
            if (($cols[self::ORDER_NUMBER_COLUMN] ?? null) === self::ORDER_NUMBER) {
                return $cols[self::STATUS_COLUMN];
            }
        }
        self::fail('Test order missing in the CSV');
    }

    private function exportRowCount(): int
    {
        return (int) Database::getConnection()->query('SELECT COUNT(*) FROM orders_exported_at')->fetchColumn();
    }
}
