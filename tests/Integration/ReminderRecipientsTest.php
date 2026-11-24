<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Models/PreOrder.php';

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

    private function insertOrder(int $arrivalHours, ?int $reminderHours): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Test', self::TEST_EMAIL]);
        $customerId = $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO customer_role_assignments (customer_id, role_id)
                       SELECT ?, id FROM customer_roles WHERE name = "vinterfoder"')->execute([$customerId]);
        // DATE_SUB with a NULL interval gives NULL, meaning "never reminded"
        $pdo->prepare('INSERT INTO pre_orders (order_number, customer_id, info_sent_at, paminnelse_sent_at)
                       VALUES ("TEST-REMINDER", ?, DATE_SUB(NOW(), INTERVAL ? HOUR), DATE_SUB(NOW(), INTERVAL ? HOUR))')
            ->execute([$customerId, $arrivalHours, $reminderHours]);
        $orderId = $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO pre_order_items (pre_order_id, product_id, quantity, unit_price_ore)
                       SELECT ?, MIN(id), 1, 100 FROM products')->execute([$orderId]);
    }
}
