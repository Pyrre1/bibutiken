<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/SiteEmails.php';
require_once __DIR__ . '/../../app/Core/SubscribeToken.php';
require_once __DIR__ . '/../../app/Controllers/Public/SubscribeController.php';

/** Self-service re-subscribe link (28c). Needs the local test database. Every test is rolled back. */
final class SubscribeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const TEST_EMAIL = 'subscribe-test@example.invalid';
    private const ROLE = 'vinterfoder';
    private const NOT_SELF_SERVICE_ROLE = 'ingen_mejl';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const UNKNOWN_CUSTOMER_ID = 2147483647;

    private int $customerId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $this->customerId = $this->insertCustomerWithoutRoles();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN];
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    /** Mail scanners open links with GET; that alone must not subscribe. */
    public function testGetShowsConfirmFormAndAddsNoRole(): void
    {
        $page = $this->request('GET', $this->linkParams());

        self::assertStringContainsString('method="post"', $page);
        self::assertStringContainsString('action="/prenumerera"', $page);
        self::assertFalse($this->hasRole(self::ROLE));
    }

    public function testPostWithValidCsrfAddsRole(): void
    {
        $this->request('POST', $this->linkParams() + ['csrf_token' => self::CSRF_TOKEN]);

        self::assertTrue($this->hasRole(self::ROLE));
    }

    /** Clicking twice, or a customer who already has the role: same page, no error. */
    public function testPostTwiceKeepsOneRole(): void
    {
        $params = $this->linkParams() + ['csrf_token' => self::CSRF_TOKEN];
        $this->request('POST', $params);

        $page = $this->request('POST', $params);

        self::assertStringNotContainsString('Något gick fel', $page);
        self::assertTrue($this->hasRole(self::ROLE));
    }

    public function testPostWithoutValidCsrfAddsNoRole(): void
    {
        $this->request('POST', $this->linkParams() + ['csrf_token' => 'wrong']);

        self::assertFalse($this->hasRole(self::ROLE));
    }

    public function testPostWithBadLinkTokenAddsNoRole(): void
    {
        $params = ['token' => 'wrong', 'csrf_token' => self::CSRF_TOKEN] + $this->linkParams();

        $page = $this->request('POST', $params);

        self::assertStringContainsString('Något gick fel', $page);
        self::assertFalse($this->hasRole(self::ROLE));
    }

    /** ingen_mejl is the owner's block: never set or cleared from a public link, even a signed one. */
    public function testRoleOutsideSelfServiceIsRejected(): void
    {
        $params = $this->linkParams(self::NOT_SELF_SERVICE_ROLE) + ['csrf_token' => self::CSRF_TOKEN];

        $page = $this->request('POST', $params);

        self::assertStringContainsString('Ogiltig roll', $page);
        self::assertFalse($this->hasRole(self::NOT_SELF_SERVICE_ROLE));
    }

    /** Old link for a deleted customer: no foreign key error (500), and no hint whether the id exists. */
    public function testUnknownCustomerShowsSamePageAsSuccess(): void
    {
        $params = $this->linkParams(self::ROLE, self::UNKNOWN_CUSTOMER_ID) + ['csrf_token' => self::CSRF_TOKEN];

        $page = $this->request('POST', $params);

        self::assertStringNotContainsString('Något gick fel', $page);
    }

    /** The shared error view told people to contact us for a manual unsubscribe. */
    public function testErrorPageDoesNotTalkAboutUnsubscribing(): void
    {
        $page = $this->request('GET', ['token' => 'wrong'] + $this->linkParams());

        self::assertStringNotContainsString('avregistrering', $page);
    }

    /** @return array{id: string, roll: string, token: string} */
    private function linkParams(string $role = self::ROLE, ?int $customerId = null): array
    {
        $customerId ??= $this->customerId;
        return [
            'id'    => (string) $customerId,
            'roll'  => $role,
            'token' => SubscribeToken::sign($customerId, $role, getenv('MAIL_SECRET_KEY')),
        ];
    }

    /** @param array<string, string> $params */
    private function request(string $method, array $params): string
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_GET  = $method === 'GET' ? $params : [];
        $_POST = $method === 'POST' ? $params : [];
        ob_start();
        SubscribeController::index();
        return (string) ob_get_clean();
    }

    private function hasRole(string $role): bool
    {
        return Customer::getCustomerWithRole($this->customerId, $role) !== null;
    }

    private function insertCustomerWithoutRoles(): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')->execute(['Test', self::TEST_EMAIL]);
        return (int) $pdo->lastInsertId();
    }
}
