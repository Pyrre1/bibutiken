<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/CustomerRetention.php';
require_once __DIR__ . '/../../app/Models/StockSeason.php';

/**
 * "Gallra gamla kunder" (130): customers inactive for 3 seasons are deleted, their
 * orders kept without a customer so stock and FIFO prices don't change.
 * Needs the local test database. Every test is rolled back.
 */
final class CustomerRetentionTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CUTOFF = '2023-01-01';
    private const OLD = '2021-08-15 10:00:00';
    private const RECENT = '2024-08-15 10:00:00';
    private const EMAIL = 'retention-test@example.invalid';
    private const OTHER_EMAIL = 'retention-other@example.invalid';
    private const SEASON_ROLE = 'vinterfoder';
    private const NO_MAIL_ROLE = 'ingen_mejl';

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

    public function testDeletesInactiveCustomerAndKeepsOrdersWithoutCustomer(): void
    {
        $customerId = $this->createCustomer(self::EMAIL, self::OLD);
        $this->assignRole($customerId, self::SEASON_ROLE, self::OLD);
        $this->logUnsubscribe($customerId);
        $orderId = $this->createOrder($customerId, self::OLD);

        CustomerRetention::pruneInactive(self::CUTOFF);

        self::assertFalse($this->customerExists($customerId));
        self::assertSame(0, $this->rowCount('customer_role_assignments', 'customer_id', $customerId));
        self::assertSame(0, $this->rowCount('customer_role_unsubscribed', 'customer_id', $customerId));
        $order = $this->order($orderId);
        self::assertNotNull($order, 'order kept: FIFO walks every order ever placed');
        self::assertNull($order['customer_id']);
        self::assertSame(1, $this->rowCount('pre_order_items', 'pre_order_id', $orderId));
    }

    /** 160: FIFO no longer reads orders from before the season close, so they can go. */
    public function testDeletesOrdersFromAClosedSeasonAndDetachesNewerOnes(): void
    {
        $customerId = $this->createCustomer(self::EMAIL, self::OLD);
        $closedSeasonOrderId = $this->createOrder($customerId, self::OLD);
        StockSeason::close();
        $currentSeasonOrderId = $this->createOrder($customerId, self::OLD);

        CustomerRetention::pruneInactive(self::CUTOFF);

        self::assertNull($this->order($closedSeasonOrderId));
        self::assertSame(0, $this->rowCount('pre_order_items', 'pre_order_id', $closedSeasonOrderId));
        $currentOrder = $this->order($currentSeasonOrderId);
        self::assertNotNull($currentOrder, 'current season order kept: FIFO still reads it');
        self::assertNull($currentOrder['customer_id']);
    }

    public static function recentActivity(): array
    {
        return [
            'order'           => ['order'],
            'signup'          => ['signup'],
            'role subscribed' => ['role'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('recentActivity')]
    public function testKeepsCustomerWithActivitySinceCutoff(string $activity): void
    {
        $customerId = $this->createCustomer(self::EMAIL, $activity === 'signup' ? self::RECENT : self::OLD);
        $this->assignRole($customerId, self::SEASON_ROLE, $activity === 'role' ? self::RECENT : self::OLD);
        $this->createOrder($customerId, self::OLD);
        if ($activity === 'order') {
            $this->createOrder($customerId, self::RECENT);
        }

        CustomerRetention::pruneInactive(self::CUTOFF);

        self::assertTrue($this->customerExists($customerId));
    }

    /** Anonymize re-adds ingen_mejl with a fresh subscribed_at; that is the owner's action, not the customer's. */
    public function testNoMailRoleIsNotActivity(): void
    {
        $customerId = $this->createCustomer(self::EMAIL, self::OLD);
        $this->assignRole($customerId, self::NO_MAIL_ROLE, self::RECENT);

        CustomerRetention::pruneInactive(self::CUTOFF);

        self::assertFalse($this->customerExists($customerId));
    }

    /** Reminder confirmation rows (28b) have no customer_id, only the address. */
    public function testDeletesMailLogRowsByCustomerAndByAddress(): void
    {
        $customerId = $this->createCustomer(self::EMAIL, self::OLD);
        $otherId = $this->createCustomer(self::OTHER_EMAIL, self::RECENT);
        $this->logMail(self::EMAIL, $customerId);
        $this->logMail(strtoupper(self::EMAIL), null);
        $this->logMail(self::OTHER_EMAIL, $otherId);

        CustomerRetention::pruneInactive(self::CUTOFF);

        self::assertSame(0, $this->mailLogCount(self::EMAIL));
        self::assertSame(1, $this->mailLogCount(self::OTHER_EMAIL));
    }

    public function testDeletesRejectedLogRowsOfAddress(): void
    {
        $this->createCustomer(self::EMAIL, self::OLD);
        Database::getConnection()
            ->prepare("INSERT INTO preorder_rejected_log (hashed_ip, attempted_email, reason) VALUES ('x', ?, 'timing')")
            ->execute([strtoupper(self::EMAIL)]);

        CustomerRetention::pruneInactive(self::CUTOFF);

        self::assertSame(0, $this->rowCount('preorder_rejected_log', 'LOWER(attempted_email)', self::EMAIL));
    }

    public function testCountMatchesNumberPruned(): void
    {
        $this->createCustomer(self::EMAIL, self::OLD);
        $this->createCustomer(self::OTHER_EMAIL, self::RECENT);
        $counted = CustomerRetention::countInactive(self::CUTOFF);

        $pruned = CustomerRetention::pruneInactive(self::CUTOFF);

        self::assertGreaterThanOrEqual(1, $counted);
        self::assertSame($counted, $pruned);
        self::assertSame(0, CustomerRetention::countInactive(self::CUTOFF));
    }

    private function createCustomer(string $email, string $createdAt): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email, created_at) VALUES (?, ?, ?)')
            ->execute(['Retention Test', $email, $createdAt]);
        return (int) $pdo->lastInsertId();
    }

    private function assignRole(int $customerId, string $roleName, string $subscribedAt): void
    {
        Database::getConnection()->prepare(
            'INSERT INTO customer_role_assignments (customer_id, role_id, subscribed_at)
             SELECT ?, id, ? FROM customer_roles WHERE name = ?'
        )->execute([$customerId, $subscribedAt, $roleName]);
    }

    private function logUnsubscribe(int $customerId): void
    {
        Database::getConnection()->prepare(
            'INSERT INTO customer_role_unsubscribed (customer_id, role_id)
             SELECT ?, id FROM customer_roles WHERE name = ?'
        )->execute([$customerId, self::SEASON_ROLE]);
    }

    private function createOrder(int $customerId, string $createdAt): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO pre_orders (order_number, customer_id, created_at) VALUES (?, ?, ?)')
            ->execute(['RT-' . bin2hex(random_bytes(4)), $customerId, $createdAt]);
        $orderId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO pre_order_items (pre_order_id, product_id, quantity, unit_price_ore)
             SELECT ?, id, 1, 100 FROM products ORDER BY id LIMIT 1'
        )->execute([$orderId]);
        return $orderId;
    }

    private function logMail(string $recipient, ?int $customerId): void
    {
        Database::getConnection()
            ->prepare("INSERT INTO mail_log (recipient, subject, customer_id, success) VALUES (?, 'Retention test', ?, 1)")
            ->execute([$recipient, $customerId]);
    }

    private function customerExists(int $customerId): bool
    {
        return $this->rowCount('customers', 'id', $customerId) === 1;
    }

    /** @return array<string, mixed>|null */
    private function order(int $orderId): ?array
    {
        $stmt = Database::getConnection()->prepare('SELECT customer_id FROM pre_orders WHERE id = ?');
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    private function mailLogCount(string $email): int
    {
        return $this->rowCount('mail_log', 'LOWER(recipient)', $email);
    }

    /** Table and column names are test constants, never input. */
    private function rowCount(string $table, string $column, int|string $value): int
    {
        $stmt = Database::getConnection()->prepare("SELECT COUNT(*) FROM {$table} WHERE {$column} = ?");
        $stmt->execute([$value]);
        return (int) $stmt->fetchColumn();
    }
}
