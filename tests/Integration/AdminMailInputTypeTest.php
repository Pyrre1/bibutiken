<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminMailController.php';

/**
 * Tampered field types in admin mail templates (145). Needs the bibdev stack; rolled back.
 * Separate processes: the admin header uses require_once, and handlers may end in exit.
 */
#[RunTestsInSeparateProcesses]
final class AdminMailInputTypeTest extends TestCase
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
        $template = ['action' => 'save_template', 'namn' => 'x', 'amne' => 'x', 'brodtext' => 'x', 'roll' => 'generell'];
        return [
            'action as array'       => [[], ['action' => ['save_template']]],
            // (int) array is 1: this pointed the save at template 1 instead of failing.
            'template_id as array'  => [[], ['template_id' => ['x']] + $template],
            'template_id as text'   => [[], ['template_id' => 'abc'] + $template],
            'namn as array'         => [[], ['namn' => ['x']] + $template],
            'amne as array'         => [[], ['amne' => ['x']] + $template],
            'brodtext as array'     => [[], ['brodtext' => ['x']] + $template],
            'roll as array'         => [[], ['roll' => ['generell']] + $template],
            'delete id as array'    => [[], ['action' => 'delete_template', 'template_id' => ['1']]],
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
            AdminMailController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
