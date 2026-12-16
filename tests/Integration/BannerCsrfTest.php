<?php

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Controllers/Admin/BannerController.php';

/**
 * Needs the local test database. Every test is rolled back.
 * Separate processes: the controller renders its view with require_once (once per process),
 * and a missing CSRF check reaches exit, which must fail the test, not end the run.
 */
#[RunTestsInSeparateProcesses]
final class BannerCsrfTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    private const TEST_MESSAGE = 'csrf-test-banner';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_SESSION = [];
        if (getenv('DB_NAME') === self::TEST_DATABASE) {
            Database::getConnection()->rollBack();
        }
    }

    /** A forged cross-site POST from a logged-in admin's browser must change nothing. */
    public function testPostWithoutValidCsrfCreatesNoBanner(): void
    {
        $page = $this->post(['action' => 'create', 'message' => self::TEST_MESSAGE, 'type' => 'info', 'csrf_token' => 'wrong']);

        self::assertStringContainsString('Ogiltig begäran', $page);
        self::assertSame(0, $this->countTestBanners());
    }

    public function testPostWithoutCsrfKeepsPreorderSetting(): void
    {
        $before = Settings::get('preorder_enabled', '1');

        $this->post(['action' => 'toggle_preorder']);

        self::assertSame($before, Settings::get('preorder_enabled', '1'));
    }

    public function testEveryFormCarriesCsrfToken(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        BannerController::index();
        $page = (string) ob_get_clean();

        $formCount = substr_count($page, '<form');
        self::assertGreaterThan(0, $formCount);
        self::assertSame($formCount, substr_count($page, 'name="csrf_token"'));
    }

    /** @param array<string, string> $params */
    private function post(array $params): string
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $params;
        ob_start();
        BannerController::index();
        return (string) ob_get_clean();
    }

    private function countTestBanners(): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM site_banners WHERE message = ?');
        $stmt->execute([self::TEST_MESSAGE]);
        return (int) $stmt->fetchColumn();
    }
}
