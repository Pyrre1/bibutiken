<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Controllers/Admin/BannerController.php';

/**
 * Tampered field types in admin banners (145). Needs the bibdev stack; rolled back.
 * Only tampered cases: a valid POST ends in redirect + exit.
 * Separate processes: the admin header uses require_once, and handlers may end in exit.
 */
#[RunTestsInSeparateProcesses]
final class BannerInputTypeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';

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

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> GET, POST */
    public static function tamperedRequests(): array
    {
        return [
            'action as array'       => [[], ['action' => ['create']]],
            'message as array'      => [[], ['action' => 'create', 'message' => ['x'], 'type' => 'info']],
            'type as array'         => [[], ['action' => 'create', 'message' => 'x', 'type' => ['info']]],
            // (int) array is 1: this pointed the action at banner 1 instead of failing.
            'id as array'           => [[], ['action' => 'delete', 'id' => ['x']]],
            'id as text'            => [[], ['action' => 'delete', 'id' => 'abc']],
            'active as array'       => [[], ['action' => 'toggle', 'id' => '1', 'active' => ['1']]],
            'direction as array'    => [[], ['action' => 'move', 'id' => '1', 'direction' => ['up']]],
            'update message array'  => [[], ['action' => 'update', 'id' => '1', 'message' => ['x'], 'type' => 'info']],
            'edit in GET as array'  => [['edit' => ['1']], []],
        ];
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    #[DataProvider('tamperedRequests')]
    public function testTamperedFieldIsBadRequest(array $get, array $post): void
    {
        $this->expectException(BadRequestException::class);
        $this->runController($get, $post);
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function runController(array $get, array $post): string
    {
        $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
        $_GET  = $get;
        $_POST = $post === [] ? [] : $post + ['csrf_token' => self::CSRF_TOKEN];
        ob_start();
        try {
            BannerController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
