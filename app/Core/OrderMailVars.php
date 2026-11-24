<?php

class OrderMailVars
{
    private const ORE_PER_KRONA = 100;

    /** @return array<string, string> placeholder name => plain-text value */
    public static function build(string $customerName, string $productLines, int $totalOre, string $orderNumber): array
    {
        return [
            'namn'    => $customerName,
            'varor'   => $productLines,
            // Older saved templates may still use {vara}
            'vara'    => $productLines,
            'pris'    => number_format($totalOre / self::ORE_PER_KRONA, 2, ',', ' '),
            'ordernr' => $orderNumber,
        ];
    }
}
