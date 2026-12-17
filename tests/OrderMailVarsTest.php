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

    public function testEveryBuiltPlaceholderIsAllowed(): void
    {
        $vars = OrderMailVars::build('Anna', 'Foder × 2 st', 'A-1');

        self::assertEqualsCanonicalizing(array_keys($vars), OrderMailVars::PLACEHOLDERS);
    }

    public function testAcceptsKnownPlaceholders(): void
    {
        $text = "Hej {namn}!\n{varor}\n{vara}\nOrder {ordernr}";

        self::assertSame([], OrderMailVars::unknownPlaceholders($text));
    }

    public function testRejectsPricePlaceholder(): void
    {
        self::assertSame(['{pris}'], OrderMailVars::unknownPlaceholders('Pris: {pris} kr'));
    }

    public function testRejectsTyposAndListsEachOnce(): void
    {
        $text = '{Namn} { namn } {} {Namn} {namn}';

        self::assertSame(['{Namn}', '{ namn }', '{}'], OrderMailVars::unknownPlaceholders($text));
    }
}
