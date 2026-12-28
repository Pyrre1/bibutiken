<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Models/Customer.php';
require_once __DIR__ . '/../../app/Controllers/Admin/CustomerController.php';

/**
 * Tampered field types and unknown ids in admin customers (71). Needs the bibdev stack; rolled back.
 * Separate processes: the admin header uses require_once, and handlers may end in exit.
 */
#[RunTestsInSeparateProcesses]
final class CustomerInputTypeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    /** Replaced by the id of the customer created in setUp (data providers run before it). */
    private const CUSTOMER_PLACEHOLDER = '{customer}';
    private const UNKNOWN_ID = '999999999';
    private const TEST_NAME = 'Typtest Kund Sjuttioett';
    private const TEST_EMAIL = 'typtest71@example.invalid';

    private int $customerId;

    protected function setUp(): void
    {
        if (getenv('DB_NAME') !== self::TEST_DATABASE) {
            self::markTestSkipped('Requires DB_NAME=' . self::TEST_DATABASE);
        }
        Database::getConnection()->beginTransaction();
        $_SESSION = ['csrf_token' => self::CSRF_TOKEN, 'admin_id' => 1];
        $this->customerId = Customer::findOrCreateCustomer(self::TEST_NAME, self::TEST_EMAIL);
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
        $customer = self::CUSTOMER_PLACEHOLDER;
        return [
            'action as array'        => [[], ['action' => ['edit_customer']]],
            // (int) array is 1: this pointed the action at customer 1 instead of failing.
            'customer_id as array'   => [[], ['action' => 'anonymize_email', 'customer_id' => ['x']]],
            'name as array'          => [[], ['action' => 'edit_customer', 'customer_id' => $customer, 'name' => ['x'], 'email' => 'a@b.se']],
            'email as array'         => [[], ['action' => 'edit_customer', 'customer_id' => $customer, 'name' => 'x', 'email' => ['a@b.se']]],
            'confirm_name as array'  => [[], ['action' => 'anonymize_full', 'customer_id' => $customer, 'confirm_name' => ['x'], 'confirm_email' => 'x']],
            'confirm_email as array' => [[], ['action' => 'anonymize_full', 'customer_id' => $customer, 'confirm_name' => 'x', 'confirm_email' => ['x']]],
            'roles as string'        => [[], ['action' => 'set_roles', 'customer_id' => $customer, 'roles' => '5']],
            'unknown role id'        => [[], ['action' => 'set_roles', 'customer_id' => $customer, 'roles' => [self::UNKNOWN_ID]]],
            'q in GET as array'      => [['q' => ['x']], []],
            'role in GET as array'   => [['role' => ['x']], []],
            'id in GET as array'     => [['id' => ['1']], []],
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

    /** @return array<string, array{array<string, string>}> */
    public static function actionsOnUnknownCustomer(): array
    {
        return [
            // Was a silent no-op UPDATE that still said "Kundinformation uppdaterad".
            'edit_customer'   => [['action' => 'edit_customer', 'name' => 'x', 'email' => 'a@b.se']],
            // Was an FK violation (500) on the ingen_mejl role insert.
            'anonymize_email' => [['action' => 'anonymize_email']],
            // Was a null customer: '' === '' passed the confirm check.
            'anonymize_full'  => [['action' => 'anonymize_full', 'confirm_name' => '', 'confirm_email' => '']],
            'set_roles'       => [['action' => 'set_roles', 'roles' => ['1']]],
        ];
    }

    /** @param array<string, mixed> $post */
    #[DataProvider('actionsOnUnknownCustomer')]
    public function testActionOnUnknownCustomerIsBadRequest(array $post): void
    {
        $this->expectException(BadRequestException::class);
        $this->runController([], $post + ['customer_id' => self::UNKNOWN_ID]);
    }

    /** ?role= (empty) filtered on a role named '' and listed nobody; the view treats '' as no filter. */
    public function testEmptyRoleFilterListsAllCustomers(): void
    {
        $page = $this->runController(['role' => ''], []);

        self::assertStringContainsString(self::TEST_NAME, $page);
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function runController(array $get, array $post): string
    {
        $post = array_map(
            fn (mixed $value): mixed => $value === self::CUSTOMER_PLACEHOLDER ? (string) $this->customerId : $value,
            $post
        );
        $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
        $_GET  = $get;
        $_POST = $post === [] ? [] : $post + ['csrf_token' => self::CSRF_TOKEN];
        ob_start();
        try {
            CustomerController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
