<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Controllers/Admin/CustomerController.php';

/**
 * Customer page keeps "Stoppa mejlutskick" and "Radera enligt GDPR" apart, so a mail stop is not taken for an erase (131).
 * Needs the bibdev stack; rolled back. Separate processes: the admin header uses require_once.
 */
#[RunTestsInSeparateProcesses]
final class CustomerEraseLabelTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const EMAIL = 'erase-label@example.invalid';

    private int $customerId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        $pdo = Database::getConnection();
        $pdo->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];
        $pdo->prepare('INSERT INTO customers (name, email) VALUES (?, ?)')
            ->execute(['Raderingsetikett Test', self::EMAIL]);
        $this->customerId = (int) $pdo->lastInsertId();
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    public function testStopMailAndGdprEraseAreSeparateHeadedSections(): void
    {
        $page = $this->runController([]);

        self::assertStringContainsString('<h3>Stoppa mejlutskick</h3>', $page);
        self::assertStringContainsString('<h3>Radera enligt GDPR</h3>', $page);
        self::assertStringNotContainsString('Radera e-postadress', $page);
        self::assertStringNotContainsString('Anonymisera helt', $page);
    }

    public function testGdprSectionNamesTheStepsOutsideTheApp(): void
    {
        $page = $this->runController([]);

        self::assertStringContainsString('CSV-exporter', $page);
        self::assertStringContainsString('inom en månad', $page);
    }

    public function testStopMailPostReportsMailStopped(): void
    {
        $page = $this->runController([
            'action'      => 'anonymize_email',
            'customer_id' => (string) $this->customerId,
            'csrf_token'  => self::CSRF_TOKEN,
        ]);

        self::assertStringContainsString('Mejlutskick till kunden stoppat.', $page);
    }

    /** @param array<string, string> $post */
    private function runController(array $post): string
    {
        $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
        $_GET  = ['id' => (string) $this->customerId];
        $_POST = $post;
        ob_start();
        try {
            CustomerController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
