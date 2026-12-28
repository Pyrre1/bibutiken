<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminOrderController.php';

/**
 * Tampered field types in admin orders (63). Needs the bibdev stack; rolled back.
 * Separate processes: the admin header uses require_once, and handlers may end in exit.
 */
#[RunTestsInSeparateProcesses]
final class AdminOrderInputTypeTest extends TestCase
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
            'action as array'        => [[], ['action' => ['delete_order']]],
            'status as array'        => [[], ['action' => 'set_manual_status', 'item_id' => '1', 'status' => ['fardig']]],
            // (int) array is 1: this pointed the action at order 1 instead of failing.
            'order_id as array'      => [[], ['action' => 'delete_order', 'order_id' => ['x']]],
            'mail_subject as array'  => [[], ['action' => 'send_info_mail', 'mail_subject' => ['x'], 'mail_body' => 'x']],
            'mail_body as array'     => [[], ['action' => 'send_reminder_mail', 'mail_subject' => 'x', 'mail_body' => ['x']]],
            'confirm field as array' => [[], ['action' => 'delete_order', 'order_id' => '1', 'confirm_order_number' => ['x']]],
            'min_days as text'       => [[], ['action' => 'get_recipient_count', 'mail_type' => 'reminder', 'min_days' => 'abc']],
            'msg in GET as array'    => [['msg' => ['x']], []],
            'order in GET as array'  => [['order' => ['1']], []],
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

    /** delivered was read without ?? : a missing field was an "undefined array key" warning. */
    public function testSetDeliveredWithoutFieldMarksNotDelivered(): void
    {
        $page = $this->runController([], ['action' => 'set_delivered', 'order_id' => '0']);

        self::assertStringContainsString('Leveransstatus uppdaterad', $page);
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
            AdminOrderController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
