<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../app/Core/Database.php';
require_once __DIR__ . '/../../app/Core/Security.php';
require_once __DIR__ . '/../../app/Core/Auth.php';
require_once __DIR__ . '/../../app/Core/BadRequestException.php';
require_once __DIR__ . '/../../app/Models/HoursPlan.php';
require_once __DIR__ . '/../../app/Controllers/Admin/HoursController.php';

/**
 * Tampered field types, impossible times and too-long text in admin opening hours (88).
 * Needs the bibdev stack; rolled back. Separate processes: the admin header uses require_once.
 */
#[RunTestsInSeparateProcesses]
final class HoursInputTypeTest extends TestCase
{
    private const TEST_DATABASE = 'bibdev';
    private const CSRF_TOKEN = 'test-csrf-token';
    /** Replaced by the default plan's id in runController (data providers run before setUp). */
    private const DEFAULT_PLAN_PLACEHOLDER = '{default}';
    private const UNKNOWN_ID = '999999999';
    private const TEST_HEADER = 'Typtest Öppettider Åttioåtta';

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
            'action as array'             => [[], ['action' => ['save_plan']]],
            // (int) array is 1: this pointed the action at plan 1 instead of failing.
            'activate id as array'        => [[], ['action' => 'activate_long', 'id' => ['x']]],
            'delete id as text'           => [[], ['action' => 'delete_week', 'id' => 'abc']],
            'mode as array'               => [[], self::savePost(['mode' => ['default']])],
            'unknown mode'                => [[], self::savePost(['mode' => 'monthly'])],
            // (int) 'abc' is 0: saveDays(0) was an FK violation (500).
            'plan_id as text'             => [[], self::savePost(['plan_id' => 'abc'])],
            'plan_id as array'            => [[], self::savePost(['plan_id' => ['1']])],
            'header_text as array'        => [[], self::savePost(['header_text' => ['x']])],
            'free_text_1 as array'        => [[], self::savePost(['free_text_1' => ['x']])],
            'free_text_2 as array'        => [[], self::savePost(['free_text_2' => ['x']])],
            'week_number as array'        => [[], self::savePost(['mode' => 'week', 'plan_id' => 'new', 'week_number' => ['1'], 'week_year' => '2027'])],
            // "Array:00" was glued into the TIME value.
            'open hour as array'          => [[], self::savePost(['open_hour_1' => ['16']])],
            // Was a strict-mode error on TIME (500).
            'hour not an option'          => [[], self::savePost(['open_hour_1' => '99'])],
            'minute not an option'        => [[], self::savePost(['close_minute_1' => '07'])],
            'closed-day minute as array'  => [[], self::savePost(['open_minute_2' => ['00']])],
            'mode in GET as array'        => [['mode' => ['view']], []],
            'id in GET as text'           => [['mode' => 'long', 'id' => 'abc'], []],
            'id in GET as array'          => [['mode' => 'long', 'id' => ['new']], []],
            'preview in GET as array'     => [['preview' => ['next']], []],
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

    /** @return array<string, array{array<string, mixed>, string}> POST, expected in the form error */
    public static function adminMistakes(): array
    {
        $tooLong = static fn (int $maxLength): string => str_repeat('å', $maxLength + 1);
        return [
            // Was saved and shown on the public page.
            'opens after it closes' => [self::savePost(['open_hour_1' => '18', 'close_hour_1' => '16']), 'Måndag'],
            'opens when it closes'  => [self::savePost(['open_hour_1' => '16', 'close_hour_1' => '16']), 'Måndag'],
            // Each was a strict-mode error (500).
            'header too long'       => [self::savePost(['header_text' => $tooLong(HoursPlan::HEADER_TEXT_MAX_LENGTH)]), 'Namn'],
            'free text 1 too long'  => [self::savePost(['free_text_1' => $tooLong(HoursPlan::FREE_TEXT_MAX_LENGTH)]), 'Fritext 1'],
            'free text 2 too long'  => [self::savePost(['free_text_2' => $tooLong(HoursPlan::FREE_TEXT_MAX_LENGTH)]), 'Fritext 2'],
        ];
    }

    /** @param array<string, mixed> $post */
    #[DataProvider('adminMistakes')]
    public function testAdminMistakeIsFormErrorAndNothingSaved(array $post, string $expectedInError): void
    {
        $before = HoursPlan::getDefault();

        $page = $this->runController([], $post);

        self::assertMatchesRegularExpression('/class="error">[^<]*' . $expectedInError . '/u', $page);
        self::assertEquals($before, HoursPlan::getDefault());
    }

    /** getById was null: "array offset on null" warning, then 'Periodplan "" aktiverad.' */
    public function testActivatingMissingPlanIsFormError(): void
    {
        $page = $this->runController([], ['action' => 'activate_long', 'id' => self::UNKNOWN_ID]);

        self::assertStringContainsString('Periodplanen finns inte längre', $page);
    }

    public function testValidSaveStoresTimes(): void
    {
        $this->runController([], self::savePost([
            'open_hour_1' => '10', 'open_minute_1' => '15', 'close_hour_1' => '20', 'close_minute_1' => '45',
        ]));

        $default = HoursPlan::getDefault();
        $monday  = array_values(array_filter($default['days'], static fn (array $day): bool => (int) $day['day_of_week'] === 1))[0];
        self::assertSame(self::TEST_HEADER, $default['header_text']);
        self::assertSame(['10:15:00', '20:45:00'], [$monday['open_time'], $monday['close_time']]);
    }

    /**
     * Save of the default plan, Monday open 16:00-18:00, the other days closed.
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function savePost(array $overrides): array
    {
        return $overrides + [
            'action'         => 'save_plan',
            'mode'           => 'default',
            'plan_id'        => self::DEFAULT_PLAN_PLACEHOLDER,
            'header_text'    => self::TEST_HEADER,
            'free_text_1'    => '',
            'free_text_2'    => '',
            'open_1'         => 'on',
            'open_hour_1'    => '16',
            'open_minute_1'  => '00',
            'close_hour_1'   => '18',
            'close_minute_1' => '00',
        ];
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    private function runController(array $get, array $post): string
    {
        $defaultPlanId = (string) HoursPlan::getDefault()['id'];
        $post = array_map(
            static fn (mixed $value): mixed => $value === self::DEFAULT_PLAN_PLACEHOLDER ? $defaultPlanId : $value,
            $post
        );
        $_SERVER['REQUEST_METHOD'] = $post === [] ? 'GET' : 'POST';
        $_GET  = $get;
        $_POST = $post === [] ? [] : $post + ['csrf_token' => self::CSRF_TOKEN];
        ob_start();
        try {
            HoursController::index();
        } finally {
            $page = (string) ob_get_clean();
        }
        return $page;
    }
}
