<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/OrderMailVars.php';

final class OrderMailVarsTest extends TestCase
{
    public function testProvidesEveryPlaceholderUsedInTemplates(): void
    {
        $vars = OrderMailVars::build('Anna', "Foder × 2 st\nLåda × 1 st", 'A-1');

        self::assertSame('Anna', $vars['namn']);
        self::assertSame("Foder × 2 st\nLåda × 1 st", $vars['varor']);
        self::assertSame('A-1', $vars['ordernr']);
    }

    public function testHasNoPricePlaceholder(): void
    {
        // Order prices are estimates; the final price depends on the wholesale round
        $vars = OrderMailVars::build('Anna', 'Foder × 2 st', 'A-1');

        self::assertArrayNotHasKey('pris', $vars);
    }

    public function testKeepsLegacyVaraPlaceholder(): void
    {
        $vars = OrderMailVars::build('Anna', 'Foder × 2 st', 'A-1');

        self::assertSame($vars['varor'], $vars['vara']);
    }
}
