<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Controllers/Public/UnsubscribeController.php';

/**
 * RFC 8058 one-click endpoint (/avregistrera/direkt).
 * Needs the local test database. Every test is rolled back.
 */
final class OneClickUnsubscribeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const TEST_EMAIL = 'one-click-test@example.com';
    private const ROLE = 'vinterfoder';
    private const ONE_CLICK_BODY = ['List-Unsubscribe' => 'One-Click'];

    private int $customerId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $this->customerId = $this->insertCustomerWithRole();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        http_response_code(200);
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    /** The mail client has no session, so there is no CSRF token to send. */
    public function testPostWithValidTokenRemovesRoleWithoutCsrf(): void
    {
        $this->request('POST', $this->linkParams());

        self::assertSame(200, http_response_code());
        self::assertFalse($this->hasRole());
    }

    /** Mail scanners open links with GET; that must never unsubscribe. */
    public function testGetIsRefusedAndKeepsRole(): void
    {
        $this->request('GET', $this->linkParams());

        self::assertSame(405, http_response_code());
        self::assertTrue($this->hasRole());
    }

    public function testPostWithBadTokenIsRefusedAndKeepsRole(): void
    {
        $this->request('POST', ['token' => 'wrong'] + $this->linkParams());

        self::assertSame(400, http_response_code());
        self::assertTrue($this->hasRole());
    }

    /** @return array{id: string, roll: string, token: string} */
    private function linkParams(): array
    {
        $secretKey = getenv('MAIL_SECRET_KEY');
        return [
            'id'    => (string) $this->customerId,
            'roll'  => self::ROLE,
            'token' => UnsubscribeToken::sign($this->customerId, self::ROLE, $secretKey),
        ];
    }

    /**
     * Link parameters always go in the query string, as in the List-Unsubscribe URL.
     * @param array<string, string> $linkParams
     */
    private function request(string $method, array $linkParams): void
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET  = $linkParams;
        $_POST = $method === 'POST' ? self::ONE_CLICK_BODY : [];
        ob_start();
        UnsubscribeController::oneClick();
        ob_end_clean();
    }

    private function hasRole(): bool
    {
        return Customer::getCustomerWithRole($this->customerId, self::ROLE) !== null;
    }

    private function insertCustomerWithRole(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Test', self::TEST_EMAIL]);
        $customerId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO customer_role_assignments (customer_id, role_id)
                       SELECT ?, id FROM customer_roles WHERE name = ?')->execute([$customerId, self::ROLE]);
        return $customerId;
    }
}
