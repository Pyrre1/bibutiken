<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/OrderMailVars.php';

final class OrderMailVarsTest extends TestCase
{
    public function testProvidesEveryPlaceholderUsedInTemplates(): void
    {
        $vars = OrderMailVars::build('Anna', "Foder × 2 st\nLåda × 1 st", 123450, 'A-1');

        self::assertSame('Anna', $vars['namn']);
        self::assertSame("Foder × 2 st\nLåda × 1 st", $vars['varor']);
        self::assertSame('1 234,50', $vars['pris']);
        self::assertSame('A-1', $vars['ordernr']);
    }

    public function testKeepsLegacyVaraPlaceholder(): void
    {
        $vars = OrderMailVars::build('Anna', 'Foder × 2 st', 100, 'A-1');

        self::assertSame($vars['varor'], $vars['vara']);
    }
}
