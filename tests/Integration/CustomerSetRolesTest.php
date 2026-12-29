<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Customer.php';

/**
 * Role checkboxes on /admin/kunder (76). subscribed_at is the consent date (proof for 28b),
 * so saving must not touch roles that stay.
 * Needs the local test database. Every test is rolled back.
 */
final class CustomerSetRolesTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const EMAIL = 'set-roles-test@example.invalid';
    private const SEASON_ROLE = 'vinterfoder';
    private const NO_MAIL_ROLE = 'ingen_mejl';
    private const CONSENT_DATE = '2025-06-01 10:00:00';
    private const UNKNOWN_ROLE_ID = 999999;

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

    public function testKeptRoleKeepsConsentDate(): void
    {
        $customerId = $this->createCustomerWithSeasonRole();

        Customer::setCustomerRoles($customerId, [$this->roleId(self::SEASON_ROLE), $this->roleId(self::NO_MAIL_ROLE)]);

        self::assertSame(self::CONSENT_DATE, $this->subscribedAt($customerId, self::SEASON_ROLE));
    }

    public function testSetsExactlyTheGivenRoles(): void
    {
        $customerId = $this->createCustomerWithSeasonRole();

        Customer::setCustomerRoles($customerId, [$this->roleId(self::NO_MAIL_ROLE)]);

        self::assertSame([self::NO_MAIL_ROLE], $this->roleNames($customerId));
    }

    /** Before, only the mail link (removeRole) wrote unsubscribe history. */
    public function testRemovedRoleIsRecordedAsUnsubscribed(): void
    {
        $customerId = $this->createCustomerWithSeasonRole();

        Customer::setCustomerRoles($customerId, []);

        self::assertSame([self::SEASON_ROLE], $this->unsubscribedRoleNames($customerId));
    }

    public function testKeptRoleIsNotRecordedAsUnsubscribed(): void
    {
        $customerId = $this->createCustomerWithSeasonRole();

        Customer::setCustomerRoles($customerId, [$this->roleId(self::SEASON_ROLE)]);

        self::assertSame([], $this->unsubscribedRoleNames($customerId));
    }

    /** A failure part-way must not leave the customer with no roles (ingen_mejl included). */
    public function testUnknownRoleChangesNothing(): void
    {
        $customerId = $this->createCustomerWithSeasonRole();

        try {
            Customer::setCustomerRoles($customerId, [$this->roleId(self::NO_MAIL_ROLE), self::UNKNOWN_ROLE_ID]);
            self::fail('Unknown role id accepted');
        } catch (InvalidArgumentException) {
        }

        self::assertSame([self::SEASON_ROLE], $this->roleNames($customerId));
        self::assertSame([], $this->unsubscribedRoleNames($customerId));
    }

    private function createCustomerWithSeasonRole(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Test', self::EMAIL]);
        $customerId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO customer_role_assignments (customer_id, role_id, subscribed_at) VALUES (?, ?, ?)')
            ->execute([$customerId, $this->roleId(self::SEASON_ROLE), self::CONSENT_DATE]);
        return $customerId;
    }

    private function roleId(string $roleName): int
    {
        $stmt = Database::getConnection()->prepare('SELECT id FROM customer_roles WHERE name = ?');
        $stmt->execute([$roleName]);
        return (int) $stmt->fetchColumn();
    }

    private function subscribedAt(int $customerId, string $roleName): string
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT cra.subscribed_at FROM customer_role_assignments cra
             JOIN customer_roles cr ON cr.id = cra.role_id
             WHERE cra.customer_id = ? AND cr.name = ?'
        );
        $stmt->execute([$customerId, $roleName]);
        return (string) $stmt->fetchColumn();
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

    /** @return list<string> */
    private function unsubscribedRoleNames(int $customerId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT cr.name FROM customer_role_unsubscribed cru
             JOIN customer_roles cr ON cr.id = cru.role_id
             WHERE cru.customer_id = ? ORDER BY cr.name'
        );
        $stmt->execute([$customerId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
