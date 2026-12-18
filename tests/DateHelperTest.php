<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/DateHelper.php';

final class DateHelperTest extends TestCase
{
    /**
     * Year boundaries where ISO week/year differ from week + 1 / calendar year.
     * 2026 has 53 ISO weeks; 2025-12-29 already belongs to ISO 2026.
     */
    public static function weekBoundaryProvider(): array
    {
        return [
            'mid-year'                     => ['2026-06-10', [2026, 24], [2026, 25]],
            'week 52 → next is week 53'    => ['2026-12-25', [2026, 52], [2026, 53]],
            'week 53 start'                => ['2026-12-28', [2026, 53], [2027, 1]],
            'Jan 1 still in week 53'       => ['2027-01-01', [2026, 53], [2027, 1]],
            'first Monday of ISO 2027'     => ['2027-01-04', [2027, 1], [2027, 2]],
            'Dec 29 already in ISO 2026'   => ['2025-12-29', [2026, 1], [2026, 2]],
            '52-week year rolls to week 1' => ['2025-12-22', [2025, 52], [2026, 1]],
        ];
    }

    #[DataProvider('weekBoundaryProvider')]
    public function testThisAndNextWeek(string $today, array $expectedThis, array $expectedNext): void
    {
        [$thisWeek, $nextWeek] = DateHelper::thisAndNextWeek(new DateTime($today));

        self::assertSame($expectedThis, $thisWeek);
        self::assertSame($expectedNext, $nextWeek);
    }

    public function testDoesNotModifyGivenDate(): void
    {
        $today = new DateTime('2026-12-25');

        DateHelper::thisAndNextWeek($today);

        self::assertSame('2026-12-25', $today->format('Y-m-d'));
    }
}
