<?php

/**
 * Resumable bulk mail (arrival / reminder) to a snapshot of orders.
 * Rows are claimed one at a time before sending, so concurrent requests never mail an order twice.
 */
class MailBatch
{
    public const TYPE_ARRIVAL  = 'arrival';
    public const TYPE_REMINDER = 'reminder';
    private const TYPES = [self::TYPE_ARRIVAL, self::TYPE_REMINDER];
    private const DUPLICATE_KEY_SQLSTATE = '23000';

    /**
     * @param list<int> $orderIds
     * @return int|null New batch id, or null when a batch of this type is already open.
     */
    public static function create(string $type, string $subject, string $body, array $orderIds): ?int
    {
        self::assertKnownType($type);
        try {
            return Database::transaction(function (PDO $pdo) use ($type, $subject, $body, $orderIds): int {
                $pdo->prepare('INSERT INTO mail_batches (type, open_type, subject, body) VALUES (?, ?, ?, ?)')
                    ->execute([$type, $type, $subject, $body]);
                $batchId = (int) $pdo->lastInsertId();
                $insertRow = $pdo->prepare('INSERT INTO mail_batch_orders (batch_id, order_id) VALUES (?, ?)');
                foreach ($orderIds as $orderId) {
                    $insertRow->execute([$batchId, $orderId]);
                }
                return $batchId;
            });
        } catch (PDOException $e) {
            // uniq_open_type: another request opened a batch of this type first
            if ($e->getCode() === self::DUPLICATE_KEY_SQLSTATE && str_contains($e->getMessage(), 'uniq_open_type')) {
                return null;
            }
            throw $e;
        }
    }

    /** Open batch of this type with progress counts, or null. */
    public static function findOpen(string $type): ?array
    {
        self::assertKnownType($type);
        $stmt = Database::getConnection()->prepare(
            self::SELECT_WITH_COUNTS . ' WHERE b.open_type = ? GROUP BY b.id'
        );
        $stmt->execute([$type]);
        return $stmt->fetch() ?: null;
    }

    public static function find(int $batchId): ?array
    {
        $stmt = Database::getConnection()->prepare(self::SELECT_WITH_COUNTS . ' WHERE b.id = ? GROUP BY b.id');
        $stmt->execute([$batchId]);
        return $stmt->fetch() ?: null;
    }

    /** @return list<int> Up to $limit order ids nobody has claimed yet. Claim each before sending. */
    public static function unclaimedOrderIds(int $batchId, int $limit): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT order_id FROM mail_batch_orders
             WHERE batch_id = ? AND claimed_at IS NULL
             ORDER BY order_id
             LIMIT ?'
        );
        $stmt->bindValue(1, $batchId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** True only for the one request that wins the row (compare-and-set). Open batches only. */
    public static function claim(int $batchId, int $orderId): bool
    {
        $stmt = Database::getConnection()->prepare(
            'UPDATE mail_batch_orders r
             JOIN mail_batches b ON b.id = r.batch_id
             SET r.claimed_at = NOW()
             WHERE r.batch_id = ? AND r.order_id = ? AND r.claimed_at IS NULL AND b.open_type IS NOT NULL'
        );
        $stmt->execute([$batchId, $orderId]);
        return $stmt->rowCount() === 1;
    }

    /** Failed send: the row goes back to the queue for the next click. */
    public static function release(int $batchId, int $orderId): void
    {
        Database::getConnection()
            ->prepare('UPDATE mail_batch_orders SET claimed_at = NULL WHERE batch_id = ? AND order_id = ? AND sent_at IS NULL')
            ->execute([$batchId, $orderId]);
    }

    /** Order picked up since the snapshot: no mail, row done. */
    public static function markSkipped(int $batchId, int $orderId): void
    {
        Database::getConnection()
            ->prepare('UPDATE mail_batch_orders SET skipped_at = NOW() WHERE batch_id = ? AND order_id = ?')
            ->execute([$batchId, $orderId]);
    }

    /** Marks the row sent and stamps the order the way the reminder rules read it. */
    public static function markSent(int $batchId, int $orderId, string $type): void
    {
        self::assertKnownType($type);
        $orderUpdate = $type === self::TYPE_ARRIVAL
            ? 'UPDATE pre_orders SET info_sent_at = NOW() WHERE id = ?'
            : 'UPDATE pre_orders SET paminnelse_sent_at = NOW(), reminders_count = reminders_count + 1 WHERE id = ?';
        Database::transaction(function (PDO $pdo) use ($batchId, $orderId, $orderUpdate): void {
            $pdo->prepare('UPDATE mail_batch_orders SET sent_at = NOW() WHERE batch_id = ? AND order_id = ?')
                ->execute([$batchId, $orderId]);
            $pdo->prepare($orderUpdate)->execute([$orderId]);
        });
    }

    /** Closes the batch once every row is claimed. A row claimed by a killed request counts as done. */
    public static function finishIfDone(int $batchId): void
    {
        Database::getConnection()->prepare(
            'UPDATE mail_batches SET finished_at = NOW(), open_type = NULL
             WHERE id = ? AND open_type IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM mail_batch_orders WHERE batch_id = ? AND claimed_at IS NULL)'
        )->execute([$batchId, $batchId]);
    }

    /** Whole seconds since the last bulk mail of any batch went out, or null if none ever did. */
    public static function secondsSinceLastSend(): ?int
    {
        $seconds = Database::getConnection()
            ->query('SELECT TIMESTAMPDIFF(SECOND, MAX(sent_at), NOW()) FROM mail_batch_orders')
            ->fetchColumn();
        return $seconds === null ? null : (int) $seconds;
    }

    public static function cancel(int $batchId): void
    {
        Database::getConnection()
            ->prepare('UPDATE mail_batches SET cancelled_at = NOW(), open_type = NULL WHERE id = ? AND open_type IS NOT NULL')
            ->execute([$batchId]);
    }

    private const SELECT_WITH_COUNTS =
        'SELECT b.id, b.type, b.open_type, b.subject, b.body, b.created_at, b.finished_at, b.cancelled_at,
                COUNT(r.order_id)              AS total_count,
                COUNT(r.sent_at)               AS sent_count,
                COUNT(r.skipped_at)            AS skipped_count,
                COUNT(CASE WHEN r.order_id IS NOT NULL AND r.claimed_at IS NULL THEN 1 END) AS unclaimed_count
         FROM mail_batches b
         LEFT JOIN mail_batch_orders r ON r.batch_id = b.id';

    private static function assertKnownType(string $type): void
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('Unknown mail batch type: ' . $type);
        }
    }
}
