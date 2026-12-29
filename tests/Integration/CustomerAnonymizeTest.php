<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Models/Customer.php';
require_once __DIR__ . '/../../app/Core/AnonymizedEmail.php';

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
    private const NAME = 'Anna Test';
    private const OTHER_EMAIL = 'anonymize-other@example.invalid';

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

    /** A real-looking domain could be registered by anyone and receive the order mail (75). */
    #[\PHPUnit\Framework\Attributes\DataProvider('anonymizeMethods')]
    public function testUsesUndeliverableAddress(string $method): void
    {
        $customerId = $this->createCustomer([self::SEASON_ROLE]);

        Customer::$method($customerId);

        $stmt = Database::getConnection()->prepare('SELECT email FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        self::assertTrue(AnonymizedEmail::isAnonymized($stmt->fetchColumn()));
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

    /** PHPMailer ErrorInfo names the address ("recipients failed: <address>"). */
    #[\PHPUnit\Framework\Attributes\DataProvider('anonymizeMethods')]
    public function testScrubsAddressFromCustomersMailLog(string $method): void
    {
        $customerId = $this->createCustomer([self::SEASON_ROLE]);
        $logId = $this->logMail(self::EMAIL, $customerId, 'Hej ' . self::NAME, 'SMTP Error: recipients failed: ' . self::EMAIL);

        Customer::$method($customerId);

        $row = $this->mailLogRow($logId);
        self::assertStringNotContainsString(self::EMAIL, $row['recipient']);
        self::assertNull($row['error_msg']);
    }

    /** Reminder confirmation mails (28b) are logged before a customer exists: no customer_id. */
    #[\PHPUnit\Framework\Attributes\DataProvider('anonymizeMethods')]
    public function testScrubsAddressFromMailLogRowsWithoutCustomer(string $method): void
    {
        $customerId = $this->createCustomer([self::SEASON_ROLE]);
        $logId = $this->logMail(strtoupper(self::EMAIL), null, 'Bekräfta', 'recipients failed: ' . self::EMAIL);

        Customer::$method($customerId);

        $row = $this->mailLogRow($logId);
        self::assertStringNotContainsStringIgnoringCase(self::EMAIL, $row['recipient']);
        self::assertNull($row['error_msg']);
    }

    /** Placeholders are substituted into the subject, so it can hold the name. */
    public function testFullAnonymizeScrubsSubject(): void
    {
        $customerId = $this->createCustomer([self::SEASON_ROLE]);
        $logId = $this->logMail(self::EMAIL, $customerId, 'Hej ' . self::NAME, null);

        Customer::anonymizeCustomer($customerId);

        self::assertStringNotContainsString(self::NAME, $this->mailLogRow($logId)['subject']);
    }

    /** "Email only" keeps the name, so the subject may keep it too. */
    public function testEmailOnlyKeepsSubject(): void
    {
        $customerId = $this->createCustomer([self::SEASON_ROLE]);
        $logId = $this->logMail(self::EMAIL, $customerId, 'Hej ' . self::NAME, null);

        Customer::anonymizeEmail($customerId);

        self::assertSame('Hej ' . self::NAME, $this->mailLogRow($logId)['subject']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('anonymizeMethods')]
    public function testLeavesOtherRecipientsMailLog(string $method): void
    {
        $customerId = $this->createCustomer([self::SEASON_ROLE]);
        $logId = $this->logMail(self::OTHER_EMAIL, null, 'Hej', 'recipients failed: ' . self::OTHER_EMAIL);

        Customer::$method($customerId);

        $row = $this->mailLogRow($logId);
        self::assertSame(self::OTHER_EMAIL, $row['recipient']);
        self::assertSame('recipients failed: ' . self::OTHER_EMAIL, $row['error_msg']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('anonymizeMethods')]
    public function testDeletesRejectedFormLogOfAddress(string $method): void
    {
        $customerId = $this->createCustomer([self::SEASON_ROLE]);
        $insert = Database::getConnection()->prepare(
            "INSERT INTO preorder_rejected_log (hashed_ip, attempted_email, reason) VALUES (?, ?, 'timing')"
        );
        $insert->execute([str_repeat('a', 64), strtoupper(self::EMAIL)]);
        $insert->execute([str_repeat('a', 64), self::OTHER_EMAIL]);

        Customer::$method($customerId);

        $stmt = Database::getConnection()->prepare(
            'SELECT LOWER(attempted_email) FROM preorder_rejected_log WHERE LOWER(attempted_email) IN (?, ?)'
        );
        $stmt->execute([self::EMAIL, self::OTHER_EMAIL]);
        self::assertSame([self::OTHER_EMAIL], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function logMail(string $recipient, ?int $customerId, string $subject, ?string $errorMessage): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO mail_log (recipient, subject, customer_id, success, error_msg) VALUES (?, ?, ?, ?, ?)'
        )->execute([$recipient, $subject, $customerId, $errorMessage === null ? 1 : 0, $errorMessage]);
        return (int) $pdo->lastInsertId();
    }

    /** @return array{recipient: string, subject: string, error_msg: ?string} */
    private function mailLogRow(int $logId): array
    {
        $stmt = Database::getConnection()->prepare('SELECT recipient, subject, error_msg FROM mail_log WHERE id = ?');
        $stmt->execute([$logId]);
        return $stmt->fetch();
    }

    /** @param list<string> $roleNames */
    private function createCustomer(array $roleNames): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute([self::NAME, self::EMAIL]);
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
