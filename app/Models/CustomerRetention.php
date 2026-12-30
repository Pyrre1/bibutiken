<?php

require_once __DIR__ . '/../Core/Database.php';
require_once __DIR__ . '/StockSeason.php';

/**
 * GDPR storage limitation (130, decisions 2026-12-22 and 2026-12-29): a customer with no
 * order, signup or role subscription in the last 3 seasons is deleted.
 * Their orders from before the last season close are deleted too (160): FIFO no longer
 * reads them (157). Newer orders are kept without customer: FIFO still walks them, so
 * deleting one would shift other orders onto older stock batches. With no customer_id an
 * order holds no personal data (pre_orders has no name or address since db/008).
 */
class CustomerRetention
{
    /** Public: the privacy policy and the order forms print it. */
    public const INACTIVE_SEASONS = 3;
    /** Set by the owner (or by anonymize), not by the customer, so it is not activity. */
    private const NO_MAIL_ROLE = 'ingen_mejl';

    private const INACTIVE_CUSTOMERS_SQL =
        'SELECT c.id, LOWER(c.email) AS email FROM customers c
         WHERE c.created_at < :cutoff_signup
           AND NOT EXISTS (
               SELECT 1 FROM pre_orders o
               WHERE o.customer_id = c.id AND o.created_at >= :cutoff_order)
           AND NOT EXISTS (
               SELECT 1 FROM customer_role_assignments a
               JOIN customer_roles r ON r.id = a.role_id
               WHERE a.customer_id = c.id AND r.name <> :no_mail_role AND a.subscribed_at >= :cutoff_role)';

    /** 1 Jan of (year − 3): activity in season 2023 keeps a customer through 2026. */
    public static function cutoffDate(DateTimeImmutable $today): string
    {
        return ((int) $today->format('Y') - self::INACTIVE_SEASONS) . '-01-01';
    }

    public static function currentCutoffDate(): string
    {
        return self::cutoffDate(new DateTimeImmutable('today'));
    }

    public static function countInactive(string $cutoffDate): int
    {
        return count(self::inactiveCustomers(Database::getConnection(), $cutoffDate));
    }

    /** @return int number of customers deleted */
    public static function pruneInactive(string $cutoffDate): int
    {
        return Database::transaction(static function (PDO $pdo) use ($cutoffDate): int {
            $customers = self::inactiveCustomers($pdo, $cutoffDate);
            foreach ($customers as $customer) {
                self::deleteCustomer($pdo, (int) $customer['id'], $customer['email']);
            }
            return count($customers);
        });
    }

    /** @return list<array{id: int|string, email: string}> */
    private static function inactiveCustomers(PDO $pdo, string $cutoffDate): array
    {
        $stmt = $pdo->prepare(self::INACTIVE_CUSTOMERS_SQL);
        $stmt->execute([
            'cutoff_signup' => $cutoffDate,
            'cutoff_order'  => $cutoffDate,
            'no_mail_role'  => self::NO_MAIL_ROLE,
            'cutoff_role'   => $cutoffDate,
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Role assignments, unsubscribe history and order lines go by ON DELETE CASCADE. */
    private static function deleteCustomer(PDO $pdo, int $customerId, string $email): void
    {
        $pdo->prepare('DELETE FROM pre_orders WHERE customer_id = ? AND id < ?')
            ->execute([$customerId, StockSeason::firstOrderId()]);
        $pdo->prepare('UPDATE pre_orders SET customer_id = NULL WHERE customer_id = ?')
            ->execute([$customerId]);
        // Reminder confirmation rows (28b) have no customer_id, only the address
        $pdo->prepare('DELETE FROM mail_log WHERE customer_id = ? OR LOWER(recipient) = ?')
            ->execute([$customerId, $email]);
        $pdo->prepare('DELETE FROM preorder_rejected_log WHERE LOWER(attempted_email) = ?')
            ->execute([$email]);
        $pdo->prepare('DELETE FROM customers WHERE id = ?')
            ->execute([$customerId]);
    }
}
