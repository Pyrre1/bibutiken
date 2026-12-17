<?php

class OrderMailVars
{
    /**
     * No price placeholder on purpose: order prices are estimates, the final
     * price depends on the wholesale round (decision 2026-11-24).
     *
     * @return array<string, string> placeholder name => plain-text value
     */
    public static function build(string $customerName, string $productLines, string $orderNumber): array
    {
        return [
            'namn'    => $customerName,
            'varor'   => $productLines,
            // Older saved templates may still use {vara}
            'vara'    => $productLines,
            'ordernr' => $orderNumber,
        ];
    }
}
