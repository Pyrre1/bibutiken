<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';
require_once __DIR__ . '/../../app/Core/SubscribeToken.php';
require_once __DIR__ . '/../../app/Controllers/Public/UnsubscribeController.php';

/** Needs the local test database. Every test is rolled back. */
final class UnsubscribeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const TEST_EMAIL = 'unsubscribe-test@example.com';
    private const ROLE = 'vinterfoder';
    private const CSRF_TOKEN = 'test-csrf-token';

    private int $customerId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $this->customerId = $this->insertCustomerWithRole();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN];
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    /** Mail scanners open links with GET; that alone must not unsubscribe. */
    public function testGetShowsConfirmFormAndKeepsRole(): void
    {
        $page = $this->request('GET', $this->linkParams());

        self::assertStringContainsString('method="post"', $page);
        self::assertTrue($this->hasRole());
    }

    /** The unsubscribe views set no title, so the tab showed only the site name. */
    public function testConfirmPageHasOwnTitle(): void
    {
        $page = $this->request('GET', $this->linkParams());

        self::assertStringContainsString('<title>Avregistrera dig - Bibutiken</title>', $page);
    }

    public function testPostWithValidCsrfRemovesRole(): void
    {
        $this->request('POST', $this->linkParams() + ['csrf_token' => self::CSRF_TOKEN]);

        self::assertFalse($this->hasRole());
    }

    /** Someone who misread what unsubscribing does can undo it on the spot (28c). */
    public function testConfirmationOffersSignedResubscribe(): void
    {
        $page = $this->request('POST', $this->linkParams() + ['csrf_token' => self::CSRF_TOKEN]);

        $subscribeToken = SubscribeToken::sign($this->customerId, self::ROLE, getenv('MAIL_SECRET_KEY'));
        self::assertStringContainsString('action="/prenumerera"', $page);
        self::assertStringContainsString('value="' . $subscribeToken . '"', $page);
    }

    public function testPostWithoutValidCsrfKeepsRole(): void
    {
        $this->request('POST', $this->linkParams() + ['csrf_token' => 'wrong']);

        self::assertTrue($this->hasRole());
    }

    public function testPostWithBadLinkTokenKeepsRole(): void
    {
        $params = ['token' => 'wrong', 'csrf_token' => self::CSRF_TOKEN] + $this->linkParams();

        $this->request('POST', $params);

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

    /** @param array<string, string> $params */
    private function request(string $method, array $params): string
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET  = $method === 'GET' ? $params : [];
        $_POST = $method === 'POST' ? $params : [];
        ob_start();
        UnsubscribeController::index();
        return (string) ob_get_clean();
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
