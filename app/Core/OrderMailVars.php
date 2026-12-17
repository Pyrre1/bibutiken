<?php

class OrderMailVars
{
    /** Every placeholder build() fills. Anything else would reach the customer as literal text. */
    public const PLACEHOLDERS = ['namn', 'varor', 'vara', 'ordernr'];

    /** Anything in braces counts, so typos like "{ namn }" or "{Namn}" are caught too. */
    private const PLACEHOLDER_PATTERN = '/\{([^{}]*)\}/u';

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

    /**
     * @return list<string> unknown placeholders in $text, with braces, each once
     */
    public static function unknownPlaceholders(string $text): array
    {
        preg_match_all(self::PLACEHOLDER_PATTERN, $text, $matches);
        $unknown = [];
        foreach ($matches[1] as $index => $name) {
            if (!in_array($name, self::PLACEHOLDERS, true)) {
                $unknown[] = $matches[0][$index];
            }
        }
        return array_values(array_unique($unknown));
    }
}
