<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Controllers/Admin/DashboardController.php';

/** Needs the local test database (the dashboard reads stats and hours). */
final class AdminTitleTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        $_SESSION = ['admin_id' => 1];
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    /** Controllers added " - Admin" and the header added " - Bibutiken Admin" on top. */
    public function testAdminHeaderAppendsSuffixOnce(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        DashboardController::index();
        $page = (string) ob_get_clean();

        self::assertStringContainsString('<title>Översikt - Bibutiken Admin</title>', $page);
    }

    /** 152: a stale cached script ran against new PHP after an update. */
    public function testAdminPageVersionsItsAssets(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        ob_start();
        DashboardController::index();
        $page = (string) ob_get_clean();

        self::assertMatchesRegularExpression('#src="/assets/js/admin-common\.js\?v=\d+"#', $page);
        self::assertMatchesRegularExpression('#href="/assets/css/admin-dashboard\.css\?v=\d+"#', $page);
    }
}
