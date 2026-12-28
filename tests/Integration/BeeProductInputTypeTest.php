<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Models/BeeProduct.php';
require_once __DIR__ . '/../../app/Controllers/Admin/AdminBeeProductController.php';

/**
 * Tampered field types, unknown type ids and too-long text in admin bee products (86).
 * Needs the bibdev stack; rolled back. Separate processes: the admin header uses require_once,
 * and the reorder handler ends in exit.
 */
#[RunTestsInSeparateProcesses]
final class BeeProductInputTypeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    /** Replaced by a real type id in runController (data providers run before setUp). */
    private const TYPE_PLACEHOLDER = '{type}';
    private const UNKNOWN_ID = '999999999';
    private const TEST_NAME = 'Typtest Honung Åttiosex';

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

    /** @return array<string, array{array<string, mixed>}> POST */
    public static function tamperedRequests(): array
    {
        return [
            'action as array'       => [['action' => ['create']]],
            // (int) array is 1: this pointed the action at product 1 instead of failing.
            'product_id as array'   => [['action' => 'delete', 'product_id' => ['x']]],
            'type_id as array'      => [self::createPost(['type_id' => ['1']])],
            'size as array'         => [self::createPost(['size' => ['500 g']])],
            'name as array'         => [self::createPost(['name' => ['x']])],
            'description as array'  => [self::createPost(['description' => ['x']])],
            // Was saved as 1 kr: (float) str_replace on an array.
            'price_kr as array'     => [self::createPost(['price_kr' => ['99']])],
            'active as array'       => [['action' => 'toggle_active', 'product_id' => '1', 'active' => ['1']]],
            'ordered_ids as string' => [['action' => 'reorder', 'ordered_ids' => '1']],
            // Was an FK violation (500): the select only offers known types.
            'unknown type_id'       => [self::createPost(['type_id' => self::UNKNOWN_ID])],
        ];
    }

    /** @param array<string, mixed> $post */
    #[DataProvider('tamperedRequests')]
    public function testTamperedFieldIsBadRequest(array $post): void
    {
        $this->expectException(BadRequestException::class);
        $this->runController($post);
    }

    /** @return array<string, array{array<string, string>, string}> POST, expected form error */
    public static function badTypedText(): array
    {
        $tooLong = static fn (int $maxLength): string => str_repeat('å', $maxLength + 1);
        return [
            // Each was a strict-mode PDOException (500).
            'size too long'        => [self::createPost(['size' => $tooLong(BeeProduct::SIZE_MAX_LENGTH)]), 'Storlek'],
            'name too long'        => [self::createPost(['name' => self::TEST_NAME . $tooLong(BeeProduct::NAME_MAX_LENGTH)]), 'Namn'],
            'description too long' => [self::createPost(['description' => $tooLong(BeeProduct::DESCRIPTION_MAX_LENGTH)]), 'Beskrivning'],
            'price as text'        => [self::createPost(['price_kr' => 'abc']), 'pris'],
            // Was saved as 1,23 kr.
            'price with thousands' => [self::createPost(['price_kr' => '1.234,50']), 'pris'],
        ];
    }

    /** @param array<string, string> $post */
    #[DataProvider('badTypedText')]
    public function testBadTypedTextIsFormErrorAndNothingSaved(array $post, string $expectedInError): void
    {
        $page = $this->runController($post);

        self::assertMatchesRegularExpression('/class="form-error"><p>[^<]*' . $expectedInError . '/u', $page);
        self::assertSame(0, $this->countTestProducts());
    }

    public function testValidCreateSavesPriceInOre(): void
    {
        $this->runController(self::createPost(['price_kr' => '125,50']));

        $stmt = Database::getConnection()->prepare('SELECT price_ore FROM local_products WHERE name = ?');
        $stmt->execute([self::TEST_NAME]);
        self::assertSame(12550, (int) $stmt->fetchColumn());
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function createPost(array $overrides): array
    {
        return $overrides + [
            'action'      => 'create',
            'type_id'     => self::TYPE_PLACEHOLDER,
            'size'        => '500 g',
            'name'        => self::TEST_NAME,
            'description' => '',
            'price_kr'    => '99',
        ];
    }

    private function countTestProducts(): int
    {
        $stmt = Database::getConnection()->prepare('SELECT COUNT(*) FROM local_products WHERE name LIKE ?');
        $stmt->execute([self::TEST_NAME . '%']);
        return (int) $stmt->fetchColumn();
    }

    /** @param array<string, mixed> $post */
    private function runController(array $post): string
    {
        $typeId = (string) BeeProduct::getAllTypes()[0]['id'];
        $post   = array_map(
            static fn (mixed $value): mixed => $value === self::TYPE_PLACEHOLDER ? $typeId : $value,
            $post
        );
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_GET  = [];
        $_POST = $post + ['csrf_token' => self::CSRF_TOKEN];
        ob_start();
        try {
            AdminBeeProductController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
