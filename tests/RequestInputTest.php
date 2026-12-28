<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/RequestInput.php';

final class RequestInputTest extends TestCase
{
    public function testStringReturnsValueUntrimmed(): void
    {
        $this->assertSame(' Anna ', RequestInput::string(['name' => ' Anna '], 'name'));
    }

    public function testStringReturnsDefaultWhenMissing(): void
    {
        $this->assertSame('', RequestInput::string([], 'name'));
        $this->assertSame('info', RequestInput::string([], 'type', 'info'));
    }

    public function testStringRejectsArray(): void
    {
        $this->expectException(BadRequestException::class);
        RequestInput::string(['name' => ['x']], 'name');
    }

    /** @return array<string, array{string, int}> */
    public static function acceptedInts(): array
    {
        return [
            'plain'          => ['42', 42],
            'zero'           => ['0', 0],
            'negative'       => ['-3', -3],
            'leading zero'   => ['05', 5],
            'spaces trimmed' => [' 7 ', 7],
        ];
    }

    #[DataProvider('acceptedInts')]
    public function testIntParsesDigits(string $raw, int $expected): void
    {
        $this->assertSame($expected, RequestInput::int(['id' => $raw], 'id'));
    }

    public function testIntReturnsDefaultWhenMissingOrEmpty(): void
    {
        $this->assertSame(0, RequestInput::int([], 'id'));
        $this->assertSame(30, RequestInput::int(['days' => ''], 'days', 30));
    }

    /** @return array<string, array{mixed}> */
    public static function rejectedInts(): array
    {
        return [
            'array'    => [['5']],
            'text'     => ['abc'],
            'decimal'  => ['5.0'],
            'trailing' => ['5x'],
            'overflow' => ['9999999999999999999999'],
        ];
    }

    #[DataProvider('rejectedInts')]
    public function testIntRejectsNonDigits(mixed $raw): void
    {
        $this->expectException(BadRequestException::class);
        RequestInput::int(['id' => $raw], 'id');
    }

    public function testIntListParsesEachElement(): void
    {
        $this->assertSame([0 => 3, 1 => 7], RequestInput::intList(['ids' => ['3', '7']], 'ids'));
    }

    public function testIntListKeepsKeys(): void
    {
        // Order rows pair product_id[i] with quantity[i] by key.
        $this->assertSame([2 => 3, 5 => 7], RequestInput::intList(['ids' => [2 => '3', 5 => '7']], 'ids'));
    }

    public function testIntListReturnsEmptyWhenMissing(): void
    {
        $this->assertSame([], RequestInput::intList([], 'ids'));
    }

    /** @return array<string, array{mixed}> */
    public static function rejectedIntLists(): array
    {
        return [
            'string, not list' => ['5'],
            'nested array'     => [[['5']]],
            'text element'     => [['5', 'abc']],
            'empty element'    => [['']],
        ];
    }

    #[DataProvider('rejectedIntLists')]
    public function testIntListRejectsBadInput(mixed $raw): void
    {
        $this->expectException(BadRequestException::class);
        RequestInput::intList(['ids' => $raw], 'ids');
    }

    public function testStringListReturnsStrings(): void
    {
        $this->assertSame([1 => 'a', 4 => ''], RequestInput::stringList(['dates' => [1 => 'a', 4 => '']], 'dates'));
        $this->assertSame([], RequestInput::stringList([], 'dates'));
    }

    /** @return array<string, array{mixed}> */
    public static function rejectedStringLists(): array
    {
        return [
            'string, not list' => ['a'],
            'nested array'     => [[['a']]],
        ];
    }

    #[DataProvider('rejectedStringLists')]
    public function testStringListRejectsBadInput(mixed $raw): void
    {
        $this->expectException(BadRequestException::class);
        RequestInput::stringList(['dates' => $raw], 'dates');
    }

    public function testDateAcceptsIsoDate(): void
    {
        $this->assertSame('2026-02-28', RequestInput::date(['d' => ' 2026-02-28 '], 'd'));
    }

    /** @return array<string, array{string}> */
    public static function unparsableDates(): array
    {
        return [
            'empty'        => [''],
            'no such day'  => ['2026-02-30'],
            'swedish form' => ['28/2 2026'],
            'with time'    => ['2026-02-28 10:00'],
            'text'         => ['igår'],
        ];
    }

    #[DataProvider('unparsableDates')]
    public function testDateReturnsNullForUnparsableText(string $raw): void
    {
        $this->assertNull(RequestInput::date(['d' => $raw], 'd'));
    }

    public function testDateReturnsNullWhenMissing(): void
    {
        $this->assertNull(RequestInput::date([], 'd'));
    }

    public function testDateRejectsArray(): void
    {
        $this->expectException(BadRequestException::class);
        RequestInput::date(['d' => ['2026-02-28']], 'd');
    }

    /** @return array<string, array{string, int}> */
    public static function acceptedPrices(): array
    {
        return [
            'whole kronor'   => ['125', 12500],
            'dot decimals'   => ['125.50', 12550],
            'comma decimals' => ['125,50', 12550],
            'one decimal'    => ['125,5', 12550],
            'zero'           => ['0', 0],
            'spaces trimmed' => [' 9.90 ', 990],
            'at max'         => [str_repeat('9', RequestInput::PRICE_MAX_KRONOR_DIGITS), (int) str_repeat('9', RequestInput::PRICE_MAX_KRONOR_DIGITS) * 100],
        ];
    }

    #[DataProvider('acceptedPrices')]
    public function testPriceOreParsesKronor(string $raw, int $expectedOre): void
    {
        $this->assertSame($expectedOre, RequestInput::priceOre(['p' => $raw], 'p'));
    }

    /** @return array<string, array{string}> */
    public static function unparsablePrices(): array
    {
        return [
            'empty'               => [''],
            'thousands separator' => ['1.234,50'],
            'three decimals'      => ['1.234'],
            'negative'            => ['-5'],
            'text'                => ['gratis'],
            'space inside'        => ['1 234'],
            'over max'            => [str_repeat('9', RequestInput::PRICE_MAX_KRONOR_DIGITS + 1)],
        ];
    }

    #[DataProvider('unparsablePrices')]
    public function testPriceOreReturnsNullForUnparsableText(string $raw): void
    {
        $this->assertNull(RequestInput::priceOre(['p' => $raw], 'p'));
    }

    public function testPriceOreRejectsArray(): void
    {
        $this->expectException(BadRequestException::class);
        RequestInput::priceOre(['p' => ['5']], 'p');
    }

    /** @return array<string, array{string, int}> */
    public static function acceptedWholeNumbers(): array
    {
        return [
            'digits'          => ['12', 12],
            'zero'            => ['0', 0],
            'leading zeros'   => ['007', 7],
            'spaces trimmed'  => [' 5 ', 5],
        ];
    }

    #[DataProvider('acceptedWholeNumbers')]
    public function testWholeNumberParsesDigits(string $raw, int $expected): void
    {
        $this->assertSame($expected, RequestInput::wholeNumber(['n' => $raw], 'n'));
    }

    /** @return array<string, array{string}> */
    public static function unparsableWholeNumbers(): array
    {
        return [
            'empty'     => [''],
            'decimal'   => ['1.5'],
            'negative'  => ['-3'],
            'text'      => ['tio'],
            'too long'  => [str_repeat('9', 19)],
        ];
    }

    #[DataProvider('unparsableWholeNumbers')]
    public function testWholeNumberReturnsNullForUnparsableText(string $raw): void
    {
        $this->assertNull(RequestInput::wholeNumber(['n' => $raw], 'n'));
    }

    public function testWholeNumberRejectsArray(): void
    {
        $this->expectException(BadRequestException::class);
        RequestInput::wholeNumber(['n' => ['5']], 'n');
    }
}
