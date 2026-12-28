<?php

require_once __DIR__ . '/BadRequestException.php';

/**
 * Typed reads from $_POST / $_GET. Pass the array in, so the checks are testable without a request.
 *
 * Two kinds of bad input:
 * - Wrong type (array for a string, text in an int field): no browser sends it → BadRequestException.
 * - Wrong text typed by a person (a date or price): date() and priceOre() return null, the caller
 *   shows a form error.
 */
final class RequestInput
{
    /** 9 999 999 kr: far above any shop price, and well inside a signed INT of öre. */
    public const PRICE_MAX_KRONOR_DIGITS = 7;
    /** 18 digits always fits a 64-bit int, so a long digit string can't wrap around. */
    private const INT_PATTERN = '/^[+-]?\d{1,18}$/';
    private const WHOLE_NUMBER_PATTERN = '/^\d{1,18}$/';
    private const DATE_FORMAT = 'Y-m-d';

    public static function string(array $source, string $key, string $default = ''): string
    {
        if (!array_key_exists($key, $source)) {
            return $default;
        }
        return self::requireString($source[$key], $key);
    }

    /** Missing or empty → $default (an empty number field sends ''). */
    public static function int(array $source, string $key, int $default = 0): int
    {
        $raw = trim(self::string($source, $key));
        if ($raw === '') {
            return $default;
        }
        return self::parseInt($raw, $key);
    }

    /** @return array<int|string, int> Keys kept: form rows pair fields by index. */
    public static function intList(array $source, string $key): array
    {
        return array_map(
            static fn (string $value): int => self::parseInt(trim($value), $key),
            self::stringList($source, $key)
        );
    }

    /** @return array<int|string, string> Keys kept: form rows pair fields by index. */
    public static function stringList(array $source, string $key): array
    {
        if (!array_key_exists($key, $source)) {
            return [];
        }
        $list = $source[$key];
        if (!is_array($list)) {
            throw new BadRequestException("Field '{$key}' must be a list");
        }
        return array_map(static fn (mixed $value): string => self::requireString($value, $key), $list);
    }

    /** Returns a valid YYYY-MM-DD date, or null when missing or not a real date. */
    public static function date(array $source, string $key): ?string
    {
        $raw  = trim(self::string($source, $key));
        $date = DateTimeImmutable::createFromFormat('!' . self::DATE_FORMAT, $raw);
        // Round-trip: createFromFormat rolls 2026-02-30 over to March instead of failing.
        if ($date === false || $date->format(self::DATE_FORMAT) !== $raw) {
            return null;
        }
        return $raw;
    }

    /**
     * A count a person typed ("12", " 5 ") → int; null for anything else (empty, "1.5", "-3", text).
     * The caller checks the range and shows a form error. 18 digits: as INT_PATTERN, no wrap-around.
     */
    public static function wholeNumber(array $source, string $key): ?int
    {
        $raw = trim(self::string($source, $key));
        if (preg_match(self::WHOLE_NUMBER_PATTERN, $raw) !== 1) {
            return null;
        }
        return (int) $raw;
    }

    /**
     * Kronor with at most 2 decimals, comma or dot ("125", "125,5", "125.50") → öre.
     * Returns null for anything else, including "1.234,50": a guessed price is worse than an error.
     */
    public static function priceOre(array $source, string $key): ?int
    {
        $raw     = trim(self::string($source, $key));
        $pattern = '/^(\d{1,' . self::PRICE_MAX_KRONOR_DIGITS . '})(?:[.,](\d{1,2}))?$/';
        if (preg_match($pattern, $raw, $parts) !== 1) {
            return null;
        }
        // Integer arithmetic: (float) "0.29" * 100 is 28.999…, which is how money gets lost.
        $kronor = (int) $parts[1];
        $ore    = (int) str_pad($parts[2] ?? '', 2, '0');
        return $kronor * 100 + $ore;
    }

    private static function requireString(mixed $value, string $key): string
    {
        if (!is_string($value)) {
            throw new BadRequestException("Field '{$key}' must be a string");
        }
        return $value;
    }

    private static function parseInt(string $raw, string $key): int
    {
        if (preg_match(self::INT_PATTERN, $raw) !== 1) {
            throw new BadRequestException("Field '{$key}' must be a whole number");
        }
        return (int) $raw;
    }
}
