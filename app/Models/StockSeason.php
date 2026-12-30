<?php

require_once __DIR__ . '/../Core/Database.php';
require_once __DIR__ . '/PreOrder.php';
require_once __DIR__ . '/Settings.php';

/**
 * Season close (157): what is left in each batch becomes the new season's opening stock,
 * old batches and shop sales are deleted, and FIFO counts only orders after the close.
 * So deleting a picked-up order no longer moves stock or later estimates.
 */
final class StockSeason
{
    // An order id, not a time: an order in the same second as the close would be counted twice.
    private const FIRST_ORDER_KEY = 'stock_season_first_order_id';
    private const CLOSED_AT_KEY = 'stock_season_closed_at';

    /** Orders with this id or higher belong to the current season. 0 before the first close. */
    public static function firstOrderId(): int
    {
        return (int) Settings::get(self::FIRST_ORDER_KEY, '0');
    }

    /** When the last season was closed (DB time), for the admin page. Null before the first close. */
    public static function closedAt(): ?string
    {
        $closedAt = Settings::get(self::CLOSED_AT_KEY);
        return $closedAt === '' ? null : $closedAt;
    }

    /**
     * What close() would do now: batches and shop sales removed, batches (rows) and units carried over.
     *
     * @return array{batches: int, sales: int, carried: int, units: int}
     */
    public static function summary(): array
    {
        $pdo = Database::getConnection();
        $carried = self::batchesWithStock(PreOrder::getLagersaldo());
        // Counts every row: a renamed product's frozen rows (80) are deleted too, but never carried.
        return [
            'batches' => (int) $pdo->query('SELECT COUNT(*) FROM lagersaldo')->fetchColumn(),
            'sales'   => (int) $pdo->query('SELECT COUNT(*) FROM local_sales')->fetchColumn(),
            'carried' => count($carried),
            'units'   => array_sum(array_column($carried, 'remaining')),
        ];
    }

    /** @return array{batches: int, sales: int, carried: int, units: int} what was done */
    public static function close(): array
    {
        return Database::transaction(function (PDO $pdo): array {
            $summary = self::summary();
            $batches = PreOrder::getLagersaldo();
            $firstOrderId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM pre_orders')->fetchColumn();
            $closedAt = (string) $pdo->query('SELECT NOW()')->fetchColumn();

            $pdo->exec('DELETE FROM local_sales');
            $pdo->exec('DELETE FROM lagersaldo');
            foreach (self::batchesWithStock($batches) as $batch) {
                self::insertCarried($pdo, $batch, (int) $batch['product_id']);
            }

            Settings::set(self::FIRST_ORDER_KEY, (string) $firstOrderId);
            Settings::set(self::CLOSED_AT_KEY, $closedAt);
            return $summary;
        });
    }

    /**
     * Rename with orders (80): what is left of the old product's stock becomes new rows on
     * the new product. The old rows stay, frozen, so old orders keep their batches.
     * Call before the old product is deprecated: deprecated products have no stock list rows.
     */
    public static function carryOver(int $fromProductId, int $toProductId): void
    {
        $pdo = Database::getConnection();
        $batches = array_filter(
            PreOrder::getLagersaldo(),
            fn(array $batch): bool => (int) $batch['product_id'] === $fromProductId
        );
        foreach (self::batchesWithStock($batches) as $batch) {
            self::insertCarried($pdo, $batch, $toProductId);
        }
    }

    /** @return list<array> batches with stock left, oldest first (getLagersaldo is newest first) */
    private static function batchesWithStock(array $batches): array
    {
        $withStock = array_filter($batches, fn(array $batch): bool => $batch['remaining'] > 0);
        return array_reverse(array_values($withStock));
    }

    /** Dated today: same date for all carried rows, so FIFO keeps their order by id. */
    private static function insertCarried(PDO $pdo, array $batch, int $productId): void
    {
        $pdo->prepare(
            'INSERT INTO lagersaldo (product_id, quantity, restocked_at, calculated_price_ore)
            VALUES (?, ?, CURDATE(), ?)'
        )->execute([$productId, $batch['remaining'], $batch['calculated_price_ore']]);
    }
}
