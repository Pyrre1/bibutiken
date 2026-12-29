<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Customer.php';

/**
 * The two erase paths on /admin/kunder: "email only" (no more mail) and full anonymize.
 * Needs the local test database. Every test is rolled back.
 */
final class CustomerAnonymizeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const EMAIL = 'anonymize-test@example.invalid';
    private const NO_MAIL_ROLE = 'ingen_mejl';
    private const SEASON_ROLE = 'vinterfoder';
    private const MOVED_ROLE_NAME = 'anonymize_test_moved';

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

    public static function anonymizeMethods(): array
    {
        return [
            'email only' => ['anonymizeEmail'],
            'full'       => ['anonymizeCustomer'],
        ];
    }

    /** A DB with another history (live import, id gap) has ingen_mejl at another id than 5. */
    #[\PHPUnit\Framework\Attributes\DataProvider('anonymizeMethods')]
    public function testAssignsNoMailRoleByNameNotById(string $method): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare('UPDATE customer_roles SET name = ? WHERE name = ?')
            ->execute([self::MOVED_ROLE_NAME, self::NO_MAIL_ROLE]);
        $pdo->prepare('INSERT INTO customer_roles (name) VALUES (?)')->execute([self::NO_MAIL_ROLE]);
        $customerId = $this->createCustomer([self::SEASON_ROLE]);

        Customer::$method($customerId);

        self::assertSame([self::NO_MAIL_ROLE], $this->roleNames($customerId));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('anonymizeMethods')]
    public function testFailsLoudlyWithoutNoMailRole(string $method): void
    {
        Database::getConnection()->prepare('UPDATE customer_roles SET name = ? WHERE name = ?')
            ->execute([self::MOVED_ROLE_NAME, self::NO_MAIL_ROLE]);
        $customerId = $this->createCustomer([self::SEASON_ROLE]);

        $this->expectException(RuntimeException::class);
        Customer::$method($customerId);
    }

    /** @param list<string> $roleNames */
    private function createCustomer(array $roleNames): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Anna Test', self::EMAIL]);
        $customerId = (int) $pdo->lastInsertId();
        $assign = $pdo->prepare(
            'INSERT INTO customer_role_assignments (customer_id, role_id)
             SELECT ?, id FROM customer_roles WHERE name = ?'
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
            'SELECT cr.name FROM customer_role_assignments cra
             JOIN customer_roles cr ON cr.id = cra.role_id
             WHERE cra.customer_id = ? ORDER BY cr.name'
        );
        $stmt->execute([$customerId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
