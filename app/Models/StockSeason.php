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
     * What close() would do now: batches and shop sales removed, batches carried over.
     *
     * @return array{batches: int, sales: int, carried: int}
     */
    public static function summary(): array
    {
        $batches = PreOrder::getLagersaldo();
        $sales = (int) Database::getConnection()->query('SELECT COUNT(*) FROM local_sales')->fetchColumn();
        return [
            'batches' => count($batches),
            'sales'   => $sales,
            'carried' => count(self::batchesWithStock($batches)),
        ];
    }

    /** @return array{batches: int, sales: int, carried: int} what was done */
    public static function close(): array
    {
        return Database::transaction(function (PDO $pdo): array {
            $summary = self::summary();
            $batches = PreOrder::getLagersaldo();
            $firstOrderId = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) + 1 FROM pre_orders')->fetchColumn();
            $closedAt = (string) $pdo->query('SELECT NOW()')->fetchColumn();

            $pdo->exec('DELETE FROM local_sales');
            $delete = $pdo->prepare('DELETE FROM lagersaldo WHERE id = ?');
            foreach ($batches as $batch) {
                $delete->execute([$batch['id']]);
            }

            $insert = $pdo->prepare(
                'INSERT INTO lagersaldo (product_id, quantity, restocked_at, calculated_price_ore)
                VALUES (?, ?, CURDATE(), ?)'
            );
            // getLagersaldo is newest first; insert oldest first so FIFO order survives (same date, id order).
            foreach (array_reverse(self::batchesWithStock($batches)) as $batch) {
                $insert->execute([$batch['product_id'], $batch['remaining'], $batch['calculated_price_ore']]);
            }

            Settings::set(self::FIRST_ORDER_KEY, (string) $firstOrderId);
            Settings::set(self::CLOSED_AT_KEY, $closedAt);
            return $summary;
        });
    }

    private static function batchesWithStock(array $batches): array
    {
        return array_values(array_filter($batches, fn(array $batch): bool => $batch['remaining'] > 0));
    }
}
