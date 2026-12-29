<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Models/PreOrder.php';
require_once __DIR__ . '/../../app/Core/AnonymizedEmail.php';

/** Needs the local test database. Every test is rolled back. */
final class ReminderRecipientsTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const TEST_EMAIL = 'reminder-test@example.com';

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

    /** @return array<string, array{int, ?int, int, bool}> */
    public static function mailHistories(): array
    {
        // arrival mail age (h), last reminder age (h) or null, min days, should get reminder
        return [
            'arrival too recent'                => [47, null, 2, false],
            'arrival old enough'                => [49, null, 2, true],
            'reminded less than 48h ago'        => [240, 47, 2, false],
            'reminded more than 48h ago'        => [240, 49, 2, true],
            'reminded inside the chosen 7 days' => [480, 72, 7, false],
            'arrival resent after reminder'     => [24, 240, 2, false],
        ];
    }

    #[DataProvider('mailHistories')]
    public function testCountsDaysFromTheLatestMail(int $arrivalHours, ?int $reminderHours, int $minDays, bool $expected): void
    {
        $this->insertOrder($arrivalHours, $reminderHours);

        $emails = array_column(PreOrder::getReminderMailRecipients($minDays), 'customer_email');

        self::assertSame($expected, in_array(self::TEST_EMAIL, $emails, true));
    }

    public function testRejectsFewerDaysThanTheMinimum(): void
    {
        $this->expectException(InvalidArgumentException::class);

        PreOrder::getReminderMailRecipients(PreOrder::MIN_DAYS_BETWEEN_MAILS - 1);
    }

    /** Unsubscribing stops season mail only; mail about an order already placed is transactional. */
    public function testUnsubscribedCustomerStillGetsArrivalMailForOpenOrder(): void
    {
        $this->insertOrder(null, null, null);

        self::assertContains(self::TEST_EMAIL, array_column(PreOrder::getInfoMailRecipients(), 'customer_email'));
    }

    public function testUnsubscribedCustomerStillGetsReminderForOpenOrder(): void
    {
        $this->insertOrder(240, null, null);

        self::assertContains(self::TEST_EMAIL, array_column(PreOrder::getReminderMailRecipients(), 'customer_email'));
    }

    /** ingen_mejl blocks only non-order mail (decision 2026-12-23): order mail is how the customer learns the goods are ready. */
    public function testIngenMejlCustomerStillGetsOrderMail(): void
    {
        $this->insertOrder(240, null, 'ingen_mejl');
        $this->insertOrder(null, null, 'ingen_mejl', 'TEST-NO-ARRIVAL');

        self::assertContains(self::TEST_EMAIL, array_column(PreOrder::getInfoMailRecipients(), 'customer_email'));
        self::assertContains(self::TEST_EMAIL, array_column(PreOrder::getReminderMailRecipients(), 'customer_email'));
    }

    /** Anonymized customers (75) never enter a batch: a refused send would block the queue (153). */
    public function testAnonymizedCustomerGetsNoOrderMail(): void
    {
        $this->insertOrder(240, null, 'ingen_mejl');
        $this->insertOrder(null, null, 'ingen_mejl', 'TEST-NO-ARRIVAL');
        $pdo = Database::getConnection();
        $pdo->prepare('UPDATE customers SET email = ? WHERE email = ?')
            ->execute([AnonymizedEmail::forCustomer(987654), self::TEST_EMAIL]);
        $orderIds = $pdo->query("SELECT id FROM pre_orders WHERE order_number LIKE 'TEST-%'")->fetchAll(PDO::FETCH_COLUMN);

        self::assertSame([], $this->testOrderNumbers(PreOrder::getInfoMailRecipients()));
        self::assertSame([], $this->testOrderNumbers(PreOrder::getReminderMailRecipients()));
        self::assertSame([], PreOrder::getUndeliveredMailRecipientsByIds(array_map('intval', $orderIds)));
    }

    /** @return list<string> */
    private function testOrderNumbers(array $recipients): array
    {
        return array_values(array_filter(
            array_column($recipients, 'order_number'),
            static fn(string $orderNumber): bool => str_starts_with($orderNumber, 'TEST-')
        ));
    }

    /** $role null = no role, like a customer who unsubscribed from vinterfoder. */
    private function insertOrder(
        ?int $arrivalHours,
        ?int $reminderHours,
        ?string $role = 'vinterfoder',
        string $orderNumber = 'TEST-REMINDER'
    ): void {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT IGNORE INTO customers (name, email) VALUES (?, ?)')->execute(['Test', self::TEST_EMAIL]);
        $customerIdStatement = $pdo->prepare('SELECT id FROM customers WHERE email = ?');
        $customerIdStatement->execute([self::TEST_EMAIL]);
        $customerId = $customerIdStatement->fetchColumn();
        if ($role !== null) {
            $pdo->prepare('INSERT IGNORE INTO customer_role_assignments (customer_id, role_id)
                           SELECT ?, id FROM customer_roles WHERE name = ?')->execute([$customerId, $role]);
        }
        // DATE_SUB with a NULL interval gives NULL, meaning "never reminded"
        $pdo->prepare('INSERT INTO pre_orders (order_number, customer_id, info_sent_at, paminnelse_sent_at)
                       VALUES (?, ?, DATE_SUB(NOW(), INTERVAL ? HOUR), DATE_SUB(NOW(), INTERVAL ? HOUR))')
            ->execute([$orderNumber, $customerId, $arrivalHours, $reminderHours]);
        $orderId = $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO pre_order_items (pre_order_id, product_id, quantity, unit_price_ore)
                       SELECT ?, MIN(id), 1, 100 FROM products')->execute([$orderId]);
    }
}
