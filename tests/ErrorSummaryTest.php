<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/ErrorSummary.php';

final class ErrorSummaryTest extends TestCase
{
    public function testLeavesOutMessageButKeepsTypeAndLocation(): void
    {
        $error = new RuntimeException('Mailfel: Invalid address: anna@example.com');

        $summary = ErrorSummary::forLog($error);

        self::assertStringNotContainsString('anna@example.com', $summary);
        self::assertMatchesRegularExpression('/^RuntimeException at ErrorSummaryTest\.php:\d+$/', $summary);
    }
}
