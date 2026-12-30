<?php

/**
 * FIFO stock allocation (34): sales take units from the oldest batch first. No DB, so the
 * same walk gives the estimated batch price per order line and "Kvar" per batch.
 * The price is an owner-only estimate, not bookkeeping.
 */
final class StockFifo
{
    public const TYPE_PREORDER = 'preorder';
    public const TYPE_LOCAL_SALE = 'local_sale';

    /**
     * @param list<array{id: int, quantity: int, price_ore: int}> $batches oldest first
     * @param list<array{type: string, id: int, quantity: int, date: string}> $events any order
     * @return array{
     *     items: array<int, array{price_ore: ?int, note: ?string}>,
     *     local_sales: array<int, ?int>,
     *     remaining: array<int, int>
     * }
     */
    public static function allocate(array $batches, array $events): array
    {
        $queue = [];
        foreach ($batches as $batch) {
            $queue[] = ['id' => $batch['id'], 'remaining' => $batch['quantity'], 'price_ore' => $batch['price_ore']];
        }

        $result = ['items' => [], 'local_sales' => [], 'remaining' => []];
        foreach (self::sortEvents($events) as $event) {
            $segments = self::take($queue, $event['quantity']);
            if ($event['type'] === self::TYPE_LOCAL_SALE) {
                $result['local_sales'][$event['id']] = self::localSalePrice($segments);
            } else {
                $result['items'][$event['id']] = self::itemPrice($segments);
            }
        }

        foreach ($queue as $batch) {
            $result['remaining'][$batch['id']] = $batch['remaining'];
        }
        return $result;
    }

    /**
     * By calendar day, then pre-orders before shop sales (36): a shop sale has a date
     * only, so comparing the full strings put it before every pre-order of that day.
     * Then exact time and id, so equal events never depend on SQL row order.
     *
     * @return list<array{type: string, id: int, quantity: int, date: string}>
     */
    private static function sortEvents(array $events): array
    {
        usort($events, fn(array $a, array $b): int => self::sortKey($a) <=> self::sortKey($b));
        return $events;
    }

    private static function sortKey(array $event): array
    {
        $dayLength = strlen('YYYY-MM-DD');
        $typeRank = $event['type'] === self::TYPE_PREORDER ? 0 : 1;
        return [substr($event['date'], 0, $dayLength), $typeRank, $event['date'], $event['id']];
    }

    /**
     * Takes $quantity units from the oldest batches; units beyond the stock get price null.
     *
     * @return list<array{qty: int, price_ore: ?int}>
     */
    private static function take(array &$queue, int $quantity): array
    {
        $segments = [];
        foreach ($queue as &$batch) {
            if ($quantity === 0) break;
            $taken = min($quantity, $batch['remaining']);
            if ($taken === 0) continue;
            $segments[] = ['qty' => $taken, 'price_ore' => $batch['price_ore']];
            $batch['remaining'] -= $taken;
            $quantity -= $taken;
        }
        unset($batch);
        if ($quantity > 0) {
            $segments[] = ['qty' => $quantity, 'price_ore' => null];
        }
        return $segments;
    }

    /** One batch → its price. Split over batches → null (rare, not worth a note). */
    private static function localSalePrice(array $segments): ?int
    {
        return count($segments) === 1 ? $segments[0]['price_ore'] : null;
    }

    /** One batch → its price, no note. Split → no single price, note like "3 à 123kr / 2 à okänt pris". */
    private static function itemPrice(array $segments): array
    {
        if (count($segments) === 1) {
            return ['price_ore' => $segments[0]['price_ore'], 'note' => null];
        }
        $parts = [];
        foreach ($segments as $segment) {
            $parts[] = $segment['price_ore'] === null
                ? $segment['qty'] . ' à okänt pris'
                : $segment['qty'] . ' à ' . ($segment['price_ore'] / 100) . 'kr';
        }
        return ['price_ore' => null, 'note' => implode(' / ', $parts)];
    }
}
