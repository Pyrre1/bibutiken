<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../app/Core/StockFifo.php';

/** FIFO allocation without a database (34). */
final class StockFifoTest extends TestCase
{
    private const OLD_BATCH = 1;
    private const NEW_BATCH = 2;
    private const OLD_PRICE_ORE = 10000;
    private const NEW_PRICE_ORE = 12000;

    public function testEachSaleIsCountedOnceAgainstTheOldestBatch(): void
    {
        $allocation = StockFifo::allocate($this->twoBatches(), [
            $this->localSale(1, 3, '2026-08-01'),
        ]);

        self::assertSame([self::OLD_BATCH => 7, self::NEW_BATCH => 10], $allocation['remaining']);
        self::assertSame(self::OLD_PRICE_ORE, $allocation['local_sales'][1]);
    }

    public function testItemSplitOverTwoBatchesGetsANoteInsteadOfAPrice(): void
    {
        $allocation = StockFifo::allocate($this->twoBatches(), [
            $this->preorder(5, 8, '2026-08-01 10:00:00'),
            $this->preorder(6, 4, '2026-08-02 10:00:00'),
        ]);

        self::assertSame(['price_ore' => self::OLD_PRICE_ORE, 'note' => null], $allocation['items'][5]);
        self::assertSame(['price_ore' => null, 'note' => '2 à 100kr / 2 à 120kr'], $allocation['items'][6]);
        self::assertSame([self::OLD_BATCH => 0, self::NEW_BATCH => 8], $allocation['remaining']);
    }

    public function testUnitsBeyondTheStockHaveUnknownPrice(): void
    {
        $allocation = StockFifo::allocate($this->twoBatches(), [
            $this->preorder(5, 22, '2026-08-01 10:00:00'),
        ]);

        self::assertSame(['price_ore' => null, 'note' => '10 à 100kr / 10 à 120kr / 2 à okänt pris'], $allocation['items'][5]);
        self::assertSame([self::OLD_BATCH => 0, self::NEW_BATCH => 0], $allocation['remaining']);
    }

    public function testNoStockGivesUnknownPrice(): void
    {
        $allocation = StockFifo::allocate([], [$this->preorder(5, 2, '2026-08-01 10:00:00')]);

        self::assertSame(['price_ore' => null, 'note' => null], $allocation['items'][5]);
        self::assertSame([], $allocation['remaining']);
    }

    public function testEventsAreTakenInDateOrderWhateverTheInputOrder(): void
    {
        $allocation = StockFifo::allocate($this->twoBatches(), [
            $this->preorder(6, 2, '2026-09-01 10:00:00'),
            $this->preorder(5, 10, '2026-08-01 10:00:00'),
        ]);

        self::assertSame(self::OLD_PRICE_ORE, $allocation['items'][5]['price_ore']);
        self::assertSame(self::NEW_PRICE_ORE, $allocation['items'][6]['price_ore']);
    }

    private function twoBatches(): array
    {
        return [
            ['id' => self::OLD_BATCH, 'quantity' => 10, 'price_ore' => self::OLD_PRICE_ORE],
            ['id' => self::NEW_BATCH, 'quantity' => 10, 'price_ore' => self::NEW_PRICE_ORE],
        ];
    }

    private function preorder(int $itemId, int $quantity, string $createdAt): array
    {
        return ['type' => StockFifo::TYPE_PREORDER, 'id' => $itemId, 'quantity' => $quantity, 'date' => $createdAt];
    }

    private function localSale(int $saleId, int $quantity, string $soldAt): array
    {
        return ['type' => StockFifo::TYPE_LOCAL_SALE, 'id' => $saleId, 'quantity' => $quantity, 'date' => $soldAt];
    }
}
