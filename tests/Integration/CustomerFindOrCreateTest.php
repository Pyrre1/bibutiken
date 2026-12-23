<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Customer.php';

/**
 * findOrCreateCustomer is called only by the public order and reminder forms, where anyone
 * can type any address. It must never change an existing customer's roles or name.
 * Needs the local test database. Every test is rolled back.
 */
final class CustomerFindOrCreateTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const EMAIL = 'find-or-create-test@example.invalid';
    private const STORED_NAME = 'Stored Name';
    private const TYPED_NAME = 'Typed By Anyone';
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

    /** The owner's "skicka ej mejl" block was wiped by anyone typing the address. */
    public function testKeepsNoMailBlock(): void
    {
        $customerId = $this->createCustomer([self::NO_MAIL_ROLE]);

        Customer::findOrCreateCustomer(self::TYPED_NAME, self::EMAIL, self::SEASON_ROLE);

        self::assertSame([self::NO_MAIL_ROLE], $this->roleNames($customerId));
    }

    /** An unsubscribed customer is re-subscribed only by their own confirmed action (28b/28c). */
    public function testDoesNotResubscribeUnsubscribedCustomer(): void
    {
        $customerId = $this->createCustomer([]);

        Customer::findOrCreateCustomer(self::TYPED_NAME, self::EMAIL, self::SEASON_ROLE);

        self::assertSame([], $this->roleNames($customerId));
    }

    public function testDoesNotOverwriteStoredName(): void
    {
        $customerId = $this->createCustomer([self::SEASON_ROLE]);

        Customer::findOrCreateCustomer(self::TYPED_NAME, self::EMAIL, self::SEASON_ROLE);

        self::assertSame(self::STORED_NAME, Customer::getCustomerById($customerId)['name']);
    }

    public function testFindsExistingCustomerCaseInsensitively(): void
    {
        $customerId = $this->createCustomer([self::SEASON_ROLE]);

        self::assertSame($customerId, Customer::findOrCreateCustomer(self::TYPED_NAME, strtoupper(self::EMAIL), self::SEASON_ROLE));
    }

    public function testNewCustomerGetsRequestedRole(): void
    {
        $customerId = Customer::findOrCreateCustomer(self::TYPED_NAME, self::EMAIL, self::SEASON_ROLE);

        self::assertSame([self::SEASON_ROLE], $this->roleNames($customerId));
        self::assertSame(self::TYPED_NAME, Customer::getCustomerById($customerId)['name']);
    }

    /** @param list<string> $roleNames */
    private function createCustomer(array $roleNames): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute([self::STORED_NAME, self::EMAIL]);
        $customerId = (int) $pdo->lastInsertId();
        $assign = $pdo->prepare(
            'INSERT INTO customer_role_assignments (customer_id, role_id) SELECT ?, id FROM customer_roles WHERE name = ?'
        );
        foreach ($roleNames as $roleName) {
            $assign->execute([$customerId, $roleName]);
        }
        return $customerId;
    }

    /** @return list<string> */
    private function roleNames(int $customerId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT r.name FROM customer_role_assignments a JOIN customer_roles r ON r.id = a.role_id
             WHERE a.customer_id = ? ORDER BY r.name'
        );
        $stmt->execute([$customerId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
