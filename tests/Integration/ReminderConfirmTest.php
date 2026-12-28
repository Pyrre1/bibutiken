<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';
require_once __DIR__ . '/../../app/Core/ReminderConfirmToken.php';
require_once __DIR__ . '/../../app/Controllers/Public/SubscribeController.php';

/** Confirm link from the reminder form's mail (28b). Needs the local test database. Every test is rolled back. */
final class ReminderConfirmTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const EMAIL = 'reminder-confirm-test@example.invalid';
    private const NAME = 'Åsa Bekräftar';
    private const STORED_NAME = 'Stored Name';
    private const ROLE = 'vinterfoder';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const SECONDS_LEFT = 3600;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN];
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    /** Mail scanners open links with GET; that alone must not sign anyone up. */
    public function testGetShowsConfirmFormAndCreatesNoCustomer(): void
    {
        $page = $this->request('GET', $this->linkParams());

        self::assertStringContainsString('action="/paminnelse/bekrafta"', $page);
        self::assertStringContainsString(Security::e(self::EMAIL), $page);
        self::assertNull($this->customerId());
    }

    public function testPostCreatesCustomerWithRole(): void
    {
        $this->confirm($this->linkParams());

        $customerId = $this->customerId();
        self::assertNotNull($customerId);
        self::assertTrue($this->hasRole($customerId, self::ROLE));
    }

    /** An unsubscribed customer signs up again: role back, stored name untouched (28 rule). */
    public function testPostAddsRoleToExistingCustomerAndKeepsName(): void
    {
        $customerId = $this->createCustomer([]);

        $this->confirm($this->linkParams());

        self::assertTrue($this->hasRole($customerId, self::ROLE));
        self::assertSame(self::STORED_NAME, $this->storedName($customerId));
    }

    /** Group 3 decision: the owner's block wins, it is never cleared from a public link. */
    public function testPostKeepsOwnersBlock(): void
    {
        $customerId = $this->createCustomer(['ingen_mejl']);

        $this->confirm($this->linkParams());

        self::assertTrue($this->hasRole($customerId, 'ingen_mejl'));
        self::assertTrue($this->hasRole($customerId, self::ROLE));
    }

    public function testExpiredLinkIsRejected(): void
    {
        $page = $this->confirm($this->linkParams(-1));

        self::assertStringContainsString('gått ut', $page);
        self::assertNull($this->customerId());
    }

    public function testChangedNameIsRejected(): void
    {
        $page = $this->confirm(['namn' => 'Someone Else'] + $this->linkParams());

        self::assertStringContainsString('Ogiltig', $page);
        self::assertNull($this->customerId());
    }

    public function testPostWithoutValidCsrfCreatesNoCustomer(): void
    {
        $this->request('POST', $this->linkParams() + ['csrf_token' => 'wrong']);

        self::assertNull($this->customerId());
    }

    /** @return array{epost: string, namn: string, giltig: string, token: string} */
    private function linkParams(int $secondsLeft = self::SECONDS_LEFT): array
    {
        $expiresAt = time() + $secondsLeft;
        return [
            'epost'  => self::EMAIL,
            'namn'   => self::NAME,
            'giltig' => (string) $expiresAt,
            'token'  => ReminderConfirmToken::sign($expiresAt, self::EMAIL, self::NAME, getenv('MAIL_SECRET_KEY')),
        ];
    }

    /** @param array<string, string> $params */
    private function confirm(array $params): string
    {
        return $this->request('POST', $params + ['csrf_token' => self::CSRF_TOKEN]);
    }

    /** @param array<string, string> $params */
    private function request(string $method, array $params): string
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET  = $method === 'GET' ? $params : [];
        $_POST = $method === 'POST' ? $params : [];
        ob_start();
        SubscribeController::confirmReminder();
        return (string) ob_get_clean();
    }

    private function customerId(): ?int
    {
        $stmt = Database::getConnection()->prepare('SELECT id FROM customers WHERE email = ?');
        $stmt->execute([self::EMAIL]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    private function hasRole(int $customerId, string $role): bool
    {
        return Customer::getCustomerWithRole($customerId, $role) !== null;
    }

    private function storedName(int $customerId): string
    {
        $stmt = Database::getConnection()->prepare('SELECT name FROM customers WHERE id = ?');
        $stmt->execute([$customerId]);
        return (string) $stmt->fetchColumn();
    }

    /** @param list<string> $roles */
    private function createCustomer(array $roles): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute([self::STORED_NAME, self::EMAIL]);
        $customerId = (int) $pdo->lastInsertId();
        foreach ($roles as $role) {
            $pdo->prepare('INSERT INTO customer_role_assignments (customer_id, role_id)
                           SELECT ?, id FROM customer_roles WHERE name = ?')->execute([$customerId, $role]);
        }
        return $customerId;
    }
}
