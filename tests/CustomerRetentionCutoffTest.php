<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Models/CustomerRetention.php';

/**
 * "No order in 3 seasons" (130): a customer whose last activity is in season 2023
 * is kept through 2026 and pruned from 1 Jan 2027.
 */
final class CustomerRetentionCutoffTest extends TestCase
{
    public function testCutoffIsFirstOfJanuaryThreeYearsBack(): void
    {
        self::assertSame('2023-01-01', CustomerRetention::cutoffDate(new DateTimeImmutable('2026-12-31')));
    }

    public function testCutoffMovesOnNewYear(): void
    {
        self::assertSame('2024-01-01', CustomerRetention::cutoffDate(new DateTimeImmutable('2027-01-01')));
    }
}
