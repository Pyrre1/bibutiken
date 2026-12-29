<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/OrderMailStatus.php';

/** CSV "Mejlstatus" from the mails actually sent (61). */
final class OrderMailStatusTest extends TestCase
{
    public function testNothingSentIsEmpty(): void
    {
        self::assertSame('', OrderMailStatus::label(null, 0, null));
    }

    public function testArrivalMailShowsInfoWithDate(): void
    {
        self::assertSame('Info 2026-08-12', OrderMailStatus::label('2026-08-12 09:30:00', 0, null));
    }

    public function testRemindersShowCountAndLastDate(): void
    {
        self::assertSame(
            'Påminnelse ×2 (senast 2026-08-20)',
            OrderMailStatus::label('2026-08-12 09:30:00', 2, '2026-08-20 14:00:00')
        );
    }
}
