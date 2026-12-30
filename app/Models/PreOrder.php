<?php

require_once __DIR__ . '/../Core/Database.php';
require_once __DIR__ . '/../Core/AnonymizedEmail.php';
require_once __DIR__ . '/../Core/StockFifo.php';
require_once __DIR__ . '/StockSeason.php';

class PreOrder
{
    /**
     * Allowed characters for the random order-number suffix.
     * Excludes visually ambiguous characters (0/O, 1/I/L) since the owner
     * may need to read these aloud or type them while searching.
     */
    private const ORDER_NUMBER_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    /** Full days (24 h each) that must pass before a customer can get a new reminder. */
    public const MIN_DAYS_BETWEEN_MAILS = 1;
    public const DEFAULT_DAYS_BETWEEN_MAILS = 7;
    /** Per IP, shared by order and reminder forms. Above 1: mobile networks and households share one IP. */
    public const SUBMITS_PER_IP_PER_HOUR = 5;

    /** local_sales.kind (161): a write-off ("Svinn") leaves stock like a sale, without one. */
    public const KIND_SALE = 'sale';
    public const KIND_WRITE_OFF = 'write_off';
    /** Column size in db/028. */
    public const WRITE_OFF_REASON_MAX_LENGTH = 200;

    /**
     * Builds an order number like "2606-7K4X9": YYMM- + 5 random safe chars.
     * Does not guarantee uniqueness by itself — insertOrder() retries on
     * collision, since a UNIQUE constraint already exists on the column.
     */
    private static function generateOrderNumber(): string
    {
        $prefix = date('ym') . '-';
        $suffix = '';
        $alphabetLength = strlen(self::ORDER_NUMBER_ALPHABET);
        for ($i = 0; $i < 5; $i++) {
            $suffix .= self::ORDER_NUMBER_ALPHABET[random_int(0, $alphabetLength - 1)];
        }
        return $prefix . $suffix;
    }

    // ── Orders ────────────────────────────────────────────────

    public static function insertOrder(string $customerName, string $customerEmail, array $items): array
    {
        require_once __DIR__ . '/Customer.php';
        $customerId = Customer::findOrCreateCustomer($customerName, $customerEmail);
        $maxAttempts = 5;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $orderNumber = self::generateOrderNumber();
            try {
                return Database::transaction(
                    fn(PDO $pdo): array => self::insertOrderRows($pdo, $orderNumber, $customerId, $items)
                );
            } catch (PDOException $e) {
                // 23000 = duplicate order number: retry with a new one.
                if ($e->getCode() !== '23000' || $attempt === $maxAttempts) {
                    throw $e;
                }
            }
        }

        throw new RuntimeException('Could not generate a unique order number.');
    }

    private static function insertOrderRows(PDO $pdo, string $orderNumber, int $customerId, array $items): array
    {
        $hasManualWork = (int) !empty(array_filter($items, fn($i) => !empty($i['needs_manual_work'])));

        $stmt = $pdo->prepare(
            'INSERT INTO pre_orders (order_number, customer_id, has_manual_work) VALUES (?, ?, ?)'
        );
        $stmt->execute([$orderNumber, $customerId, $hasManualWork]);
        $orderId = (int) $pdo->lastInsertId();

        $itemStmt = $pdo->prepare(
            'INSERT INTO pre_order_items (pre_order_id, product_id, quantity, unit_price_ore, needs_manual_work, manual_work_status)
            VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($items as $item) {
            $itemStmt->execute([
                $orderId,
                $item['product_id'],
                $item['quantity'],
                $item['unit_price_ore'],
                $item['needs_manual_work'] ?? 0,
                !empty($item['needs_manual_work']) ? 'ej_behandlad' : 'ej_tillämplig',
            ]);
        }
        self::recalcProducts(array_column($items, 'product_id'));

        return ['id' => $orderId, 'order_number' => $orderNumber, 'customer_id' => $customerId];
    }

    public static function getAllOrders(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query(
            'SELECT o.id, o.order_number, c.name AS customer_name, c.email AS customer_email,
                    o.created_at, o.is_delivered, o.has_manual_work,
                    o.info_sent_at, o.reminders_count,
                    EXISTS (
                        SELECT 1 FROM pre_order_items i
                        WHERE i.pre_order_id = o.id AND i.needs_manual_work = 1
                    ) AS has_any_manual_item
            FROM pre_orders o
            JOIN customers c ON c.id = o.customer_id
            ORDER BY o.is_delivered ASC, o.created_at ASC'
        );
        return $stmt->fetchAll();
    }

    public static function getOrderWithItems(int $orderId): ?array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'SELECT o.id, o.order_number, c.name AS customer_name, c.email AS customer_email,
                    o.created_at, o.is_delivered, o.has_manual_work
            FROM pre_orders o
            JOIN customers c ON c.id = o.customer_id
            WHERE o.id = ?'
        );
        $stmt->execute([$orderId]);
        $order = $stmt->fetch();
        if (!$order) return null;

        $stmt2 = $pdo->prepare(
            'SELECT i.id, i.product_id, p.name AS product_name,
                    i.quantity, i.unit_price_ore, i.actual_price_ore,
                    i.needs_manual_work, i.manual_work_status
            FROM pre_order_items i
            JOIN products p ON p.id = i.product_id
            WHERE i.pre_order_id = ?
            ORDER BY p.sort_order'
        );
        $stmt2->execute([$orderId]);
        $order['items'] = $stmt2->fetchAll();
        return $order;
    }

    public static function getOrderSummaryByProduct(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query(
            'SELECT p.name, SUM(i.quantity) AS total_qty
            FROM pre_order_items i
            JOIN products p ON p.id = i.product_id
            JOIN pre_orders po ON po.id = i.pre_order_id
            WHERE YEAR(po.created_at) = YEAR(NOW())
            GROUP BY p.id, p.name
            ORDER BY p.sort_order'
        );
        return $stmt->fetchAll();
    }

    public static function getOrderStats(): array
    {
        $pdo = Database::getConnection();
        $total = (int) $pdo->query(
            'SELECT COUNT(*) FROM pre_orders WHERE YEAR(created_at) = YEAR(NOW())'
        )->fetchColumn();
        $delivered = (int) $pdo->query(
            'SELECT COUNT(*) FROM pre_orders WHERE is_delivered = 1 AND YEAR(created_at) = YEAR(NOW())'
        )->fetchColumn();
        $manualPending = (int) $pdo->query(
            'SELECT COUNT(*) FROM pre_orders WHERE has_manual_work = 1 AND is_delivered = 0 AND YEAR(created_at) = YEAR(NOW())'
        )->fetchColumn();
        return [
            'total_orders'   => $total,
            'delivered'      => $delivered,
            'manual_pending' => $manualPending,
        ];
    }

    public static function setDelivered(int $orderId, bool $delivered): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare('UPDATE pre_orders SET is_delivered = ? WHERE id = ?')
            ->execute([(int) $delivered, $orderId]);
    }

    public static function setManualWorkStatus(int $itemId, string $status): void
    {
        if (!in_array($status, ['ej_tillämplig', 'ej_behandlad', 'fardig'])) return;
        $pdo = Database::getConnection();

        $pdo->prepare('UPDATE pre_order_items SET manual_work_status = ? WHERE id = ?')
            ->execute([$status, $itemId]);

        $row = $pdo->prepare('SELECT pre_order_id FROM pre_order_items WHERE id = ?');
        $row->execute([$itemId]);
        $orderId = (int) $row->fetchColumn();

        $count = $pdo->prepare(
            'SELECT COUNT(*) FROM pre_order_items
            WHERE pre_order_id = ? AND needs_manual_work = 1 AND manual_work_status = "ej_behandlad"'
        );
        $count->execute([$orderId]);
        $pending = (int) $count->fetchColumn();

        $pdo->prepare('UPDATE pre_orders SET has_manual_work = ? WHERE id = ?')
            ->execute([$pending > 0 ? 1 : 0, $orderId]);
    }

    public static function deleteOrder(int $orderId): void
    {
        $pdo = Database::getConnection();
        $products = $pdo->prepare('SELECT DISTINCT product_id FROM pre_order_items WHERE pre_order_id = ?');
        $products->execute([$orderId]);
        $productIds = $products->fetchAll(PDO::FETCH_COLUMN);

        $pdo->prepare('DELETE FROM pre_orders WHERE id = ?')->execute([$orderId]);
        self::recalcProducts($productIds);
    }

    public static function updateOrderItem(int $itemId, int $productId, int $quantity): void
    {
        $pdo = Database::getConnection();
        
        $prod = $pdo->prepare('SELECT needs_manual_work FROM products WHERE id = ?');
        $prod->execute([$productId]);
        $product = $prod->fetch();
        if (!$product) return;

        $old = $pdo->prepare('SELECT product_id FROM pre_order_items WHERE id = ?');
        $old->execute([$itemId]);
        $oldProductId = $old->fetchColumn();

        // unit_price_ore is never written here (162): it is the price when the line was made,
        // and a later list price or product change must not rewrite it.
        // Same product (33): the one "Spara" form always posts product + quantity, so keep
        // the manual-work flag and status; only a new product starts the work over.
        if ((int) $oldProductId === $productId) {
            $pdo->prepare('UPDATE pre_order_items SET quantity = ? WHERE id = ?')
                ->execute([$quantity, $itemId]);
        } else {
            $pdo->prepare(
                'UPDATE pre_order_items
                SET product_id = ?, quantity = ?, needs_manual_work = ?, manual_work_status = ?
                WHERE id = ?'
            )->execute([
                $productId,
                $quantity,
                $product['needs_manual_work'],
                $product['needs_manual_work'] ? 'ej_behandlad' : 'ej_tillämplig',
                $itemId,
            ]);
        }
        self::recalcProducts([$oldProductId, $productId]);

        $row = $pdo->prepare('SELECT pre_order_id FROM pre_order_items WHERE id = ?');
        $row->execute([$itemId]);
        $orderId = (int) $row->fetchColumn();

        $count = $pdo->prepare(
            'SELECT COUNT(*) FROM pre_order_items
            WHERE pre_order_id = ? AND needs_manual_work = 1 AND manual_work_status = "ej_behandlad"'
        );
        $count->execute([$orderId]);
        $pending = (int) $count->fetchColumn();

        $pdo->prepare('UPDATE pre_orders SET has_manual_work = ? WHERE id = ?')
            ->execute([$pending > 0 ? 1 : 0, $orderId]);
    }

    public static function deleteOrderItem(int $itemId): void
    {
        $pdo = Database::getConnection();

        $row = $pdo->prepare('SELECT pre_order_id, product_id FROM pre_order_items WHERE id = ?');
        $row->execute([$itemId]);
        $item = $row->fetch();
        if (!$item) return;
        $orderId = (int) $item['pre_order_id'];

        $pdo->prepare('DELETE FROM pre_order_items WHERE id = ?')->execute([$itemId]);
        self::recalcProducts([$item['product_id']]);

        $count = $pdo->prepare(
            'SELECT COUNT(*) FROM pre_order_items
            WHERE pre_order_id = ? AND needs_manual_work = 1 AND manual_work_status = "ej_behandlad"'
        );
        $count->execute([$orderId]);
        $pending = (int) $count->fetchColumn();

        $pdo->prepare('UPDATE pre_orders SET has_manual_work = ? WHERE id = ?')
            ->execute([$pending > 0 ? 1 : 0, $orderId]);
    }

    public static function addOrderItem(int $orderId, int $productId, int $quantity): void
    {
        $pdo = Database::getConnection();

        $prod = $pdo->prepare('SELECT price_ore, needs_manual_work FROM products WHERE id = ?');
        $prod->execute([$productId]);
        $product = $prod->fetch();
        if (!$product) return;

        $pdo->prepare(
            'INSERT INTO pre_order_items (pre_order_id, product_id, quantity, unit_price_ore, needs_manual_work, manual_work_status)
            VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $orderId,
            $productId,
            $quantity,
            $product['price_ore'],
            $product['needs_manual_work'],
            $product['needs_manual_work'] ? 'ej_behandlad' : 'ej_tillämplig',
        ]);
        self::recalcProducts([$productId]);

        $count = $pdo->prepare(
            'SELECT COUNT(*) FROM pre_order_items
            WHERE pre_order_id = ? AND needs_manual_work = 1 AND manual_work_status = "ej_behandlad"'
        );
        $count->execute([$orderId]);
        $pdo->prepare('UPDATE pre_orders SET has_manual_work = ? WHERE id = ?')
            ->execute([(int) $count->fetchColumn() > 0 ? 1 : 0, $orderId]);
    }

    
    // ── FIFO price calculation ─────────────────────────────────

    /**
     * Recalculates actual_price_ore and actual_price_note for all
     * pre_order_items of a given product, and calculated_price_ore of its
     * local sales. Call after any lagersaldo or local_sales change for that product.
     */
    public static function recalcProductPrices(int $productId): void
    {
        $pdo = Database::getConnection();
        $allocation = StockFifo::allocate(self::fifoBatches($productId), self::fifoEvents($productId));

        $itemStmt = $pdo->prepare(
            'UPDATE pre_order_items SET actual_price_ore = ?, actual_price_note = ? WHERE id = ?'
        );
        foreach ($allocation['items'] as $itemId => $price) {
            $itemStmt->execute([$price['price_ore'], $price['note'], $itemId]);
        }

        $saleStmt = $pdo->prepare('UPDATE local_sales SET calculated_price_ore = ? WHERE id = ?');
        foreach ($allocation['local_sales'] as $saleId => $priceOre) {
            $saleStmt->execute([$priceOre, $saleId]);
        }
    }

    /**
     * Every order change shifts later orders between batches (60), so callers pass
     * each product the change touched. Ids may repeat or be false (row not found).
     */
    private static function recalcProducts(array $productIds): void
    {
        foreach (array_unique(array_filter(array_map('intval', $productIds))) as $productId) {
            self::recalcProductPrices($productId);
        }
    }

    /** @return list<array{id: int, quantity: int, price_ore: int}> oldest first */
    private static function fifoBatches(int $productId): array
    {
        $stmt = Database::getConnection()->prepare(
            'SELECT id, quantity, calculated_price_ore
            FROM lagersaldo
            WHERE product_id = ?
            ORDER BY restocked_at ASC, created_at ASC, id ASC'
        );
        $stmt->execute([$productId]);
        return array_map(fn(array $row): array => [
            'id'        => (int) $row['id'],
            'quantity'  => (int) $row['quantity'],
            'price_ore' => (int) $row['calculated_price_ore'],
        ], $stmt->fetchAll());
    }

    /** @return list<array{type: string, id: int, quantity: int, date: string}> */
    private static function fifoEvents(int $productId): array
    {
        $pdo = Database::getConnection();
        $events = [];

        $sales = $pdo->prepare('SELECT id, quantity, sold_at FROM local_sales WHERE product_id = ?');
        $sales->execute([$productId]);
        foreach ($sales->fetchAll() as $sale) {
            $events[] = [
                'type'     => StockFifo::TYPE_LOCAL_SALE,
                'id'       => (int) $sale['id'],
                'quantity' => (int) $sale['quantity'],
                'date'     => $sale['sold_at'],
            ];
        }

        // Orders from a closed season (157) are already in the opening stock; their estimates stay frozen.
        $items = $pdo->prepare(
            'SELECT i.id, i.quantity, o.created_at
            FROM pre_order_items i
            JOIN pre_orders o ON o.id = i.pre_order_id
            WHERE i.product_id = ? AND o.id >= ?'
        );
        $items->execute([$productId, StockSeason::firstOrderId()]);
        foreach ($items->fetchAll() as $item) {
            $events[] = [
                'type'     => StockFifo::TYPE_PREORDER,
                'id'       => (int) $item['id'],
                'quantity' => (int) $item['quantity'],
                'date'     => $item['created_at'],
            ];
        }
        return $events;
    }

    // ── Lagersaldo ─────────────────────────────────────────────

    /**
     * Every stock batch with its FIFO remainder ("Kvar"). Batches older than a year
     * with nothing left are marked hidden. Deprecated products are left out: after a
     * rename their stock lives on in the new product (80).
     */
    public static function getLagersaldo(): array
    {
        $pdo = Database::getConnection();
        $rows = $pdo->query(
            'SELECT l.id, l.product_id, p.name AS product_name,
                    l.quantity, l.restocked_at, l.calculated_price_ore
            FROM lagersaldo l
            JOIN products p ON p.id = l.product_id
            WHERE p.deprecated = 0
            ORDER BY l.restocked_at DESC, l.created_at DESC, l.id DESC'
        )->fetchAll();

        $remainingByBatch = [];
        foreach (array_unique(array_column($rows, 'product_id')) as $productId) {
            $allocation = StockFifo::allocate(self::fifoBatches((int) $productId), self::fifoEvents((int) $productId));
            $remainingByBatch += $allocation['remaining'];
        }

        $cutoff = date('Y-m-d', strtotime('-1 year'));
        foreach ($rows as &$row) {
            $row['remaining'] = $remainingByBatch[(int) $row['id']];
            $row['hidden'] = ($row['restocked_at'] < $cutoff && $row['remaining'] <= 0);
        }
        unset($row);
        return $rows;
    }

    public static function addLagersaldo(int $productId, int $quantity, string $date, int $priceOre): int
    {
        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO lagersaldo (product_id, quantity, restocked_at, calculated_price_ore)
            VALUES (?, ?, ?, ?)'
        )->execute([$productId, $quantity, $date, $priceOre]);
        $id = (int)$pdo->lastInsertId();
        self::recalcProductPrices($productId);
        return $id;
    }

    public static function deleteLagersaldo(int $id): void
    {
        $pdo = Database::getConnection();
        $row = $pdo->prepare('SELECT product_id FROM lagersaldo WHERE id = ?');
        $row->execute([$id]);
        $productId = (int)$row->fetchColumn();
        $pdo->prepare('DELETE FROM lagersaldo WHERE id = ?')->execute([$id]);
        if ($productId) self::recalcProductPrices($productId);
    }

    // ── Local sales ────────────────────────────────────────────

    public static function addLocalSales(array $rows): void
    {
        // $rows: array of ['product_id'=>int, 'quantity'=>int, 'sold_at'=>'YYYY-MM-DD']
        $pdo = Database::getConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO local_sales (product_id, quantity, sold_at) VALUES (?, ?, ?)'
        );
        $affectedProducts = [];
        foreach ($rows as $r) {
            $stmt->execute([(int)$r['product_id'], (int)$r['quantity'], $r['sold_at']]);
            $affectedProducts[(int)$r['product_id']] = true;
        }
        foreach (array_keys($affectedProducts) as $productId) {
            self::recalcProductPrices($productId);
        }
    }

    /** Shop sales and write-offs (161), newest first. */
    public static function getLocalSales(): array
    {
        $pdo = Database::getConnection();
        $stmt = $pdo->query(
            'SELECT ls.id, ls.product_id, p.name AS product_name,
                    ls.quantity, ls.sold_at, ls.kind, ls.reason
            FROM local_sales ls
            JOIN products p ON p.id = ls.product_id
            ORDER BY ls.sold_at DESC, ls.created_at DESC, ls.id DESC'
        );
        return $stmt->fetchAll();
    }

    /** Units out of stock without a sale (broken, lost, own use). FIFO takes them like a shop sale. */
    public static function addWriteOff(int $productId, int $quantity, string $date, ?string $reason): void
    {
        Database::getConnection()->prepare(
            'INSERT INTO local_sales (product_id, quantity, sold_at, kind, reason) VALUES (?, ?, ?, ?, ?)'
        )->execute([$productId, $quantity, $date, self::KIND_WRITE_OFF, $reason]);
        self::recalcProductPrices($productId);
    }

    public static function deleteLocalSale(int $id): void
    {
        $pdo = Database::getConnection();
        $row = $pdo->prepare('SELECT product_id FROM local_sales WHERE id = ?');
        $row->execute([$id]);
        $productId = (int)$row->fetchColumn();
        $pdo->prepare('DELETE FROM local_sales WHERE id = ?')->execute([$id]);
        if ($productId) self::recalcProductPrices($productId);
    }

    // ── Email send queries ─────────────────────────────────────

    /**
     * Fetch orders eligible for "varor anlända" info mail.
     * Excludes: already sent (info_sent_at IS NOT NULL), delivered orders.
     * No role filter: unsubscribing and ingen_mejl stop non-order mail, not mail about an order already placed.
     */
    public static function getInfoMailRecipients(bool $excludeAlreadySent = true): array
    {
        $pdo = Database::getConnection();

        $sql = self::MAIL_RECIPIENT_SELECT . ' WHERE o.is_delivered = 0';

        if ($excludeAlreadySent) {
            $sql .= ' AND o.info_sent_at IS NULL';
        }

        $sql .= ' GROUP BY o.id, c.id ORDER BY o.created_at ASC';

        return $pdo->query($sql)->fetchAll();
    }

    /**
     * Fetch orders eligible for reminder mail.
     * Excludes: delivered,
     * and orders where the latest mail (info or reminder) is newer than $minDaysSinceLastMail days.
     */
    public static function getReminderMailRecipients(int $minDaysSinceLastMail = self::DEFAULT_DAYS_BETWEEN_MAILS): array
    {
        if ($minDaysSinceLastMail < self::MIN_DAYS_BETWEEN_MAILS) {
            throw new InvalidArgumentException('Reminders need at least ' . self::MIN_DAYS_BETWEEN_MAILS . ' days between mails.');
        }

        $pdo = Database::getConnection();

        $sql = self::MAIL_RECIPIENT_SELECT . '
                WHERE o.is_delivered = 0
                    AND o.info_sent_at IS NOT NULL
                    AND GREATEST(o.info_sent_at, COALESCE(o.paminnelse_sent_at, o.info_sent_at))
                        <= DATE_SUB(NOW(), INTERVAL ? DAY)
                GROUP BY o.id, c.id
                ORDER BY o.created_at ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$minDaysSinceLastMail]);
        return $stmt->fetchAll();
    }

    /**
     * Current recipient data for orders still waiting for pickup, keyed by order id.
     * Read at send time, so a batch uses today's name, address and items.
     *
     * @param list<int> $orderIds
     * @return array<int, array>
     */
    public static function getUndeliveredMailRecipientsByIds(array $orderIds): array
    {
        if ($orderIds === []) return [];
        $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
        $stmt = Database::getConnection()->prepare(
            self::MAIL_RECIPIENT_SELECT . " WHERE o.is_delivered = 0 AND o.id IN ($placeholders) GROUP BY o.id, c.id"
        );
        $stmt->execute(array_values($orderIds));
        $recipients = [];
        foreach ($stmt->fetchAll() as $row) {
            $recipients[(int) $row['order_id']] = $row;
        }
        return $recipients;
    }

    // Anonymized customers (75) never enter a batch: a refused send would block the queue (153)
    // No DISTINCT in vara (32): two identical lines are two lines, one per item row.
    private const MAIL_RECIPIENT_SELECT =
        'SELECT o.id AS order_id, o.order_number,
                o.info_sent_at, o.paminnelse_sent_at, o.reminders_count,
                c.id AS customer_id, c.name AS customer_name, c.email AS customer_email,
                GROUP_CONCAT(p.name, " × ", i.quantity, " st" ORDER BY p.sort_order, i.id SEPARATOR "\n") AS vara
         FROM pre_orders o
         JOIN customers c ON c.id = o.customer_id
             AND c.email NOT LIKE "%@' . AnonymizedEmail::DOMAIN . '"
         JOIN pre_order_items i ON i.pre_order_id = o.id
         JOIN products p ON p.id = i.product_id';

    // ── Spam protection ────────────────────────────────────────

    private const IP_HASH_ALGORITHM = 'sha256';
    private const IP_HASH_PURPOSE = 'ip';
    /** Retention of the hashed IP: the rate limit only looks one hour back. Public: the privacy policy prints it. */
    public const RATE_LIMIT_RETENTION_HOURS = 2;
    /** Rejected submits (hashed IP + typed address) kept to spot abuse. Public: the privacy policy prints it. */
    public const REJECTED_LOG_RETENTION_DAYS = 30;

    /**
     * Keyed hash (HMAC): the IPv4 space can be hashed in minutes, so a salt kept in the
     * repo would make the stored value reversible (35). Purpose prefix: same key as the mail links.
     */
    public static function hashIp(string $ip, string $secretKey): string
    {
        return hash_hmac(self::IP_HASH_ALGORITHM, self::IP_HASH_PURPOSE . ':' . $ip, $secretKey);
    }

    public static function checkRateLimit(string $hashedIp): bool
    {
        $pdo = Database::getConnection();

        // Lazy cleanup
        $pdo->prepare(
            'DELETE FROM preorder_rate_limit WHERE attempted_at < DATE_SUB(NOW(), INTERVAL ? HOUR)'
        )->execute([self::RATE_LIMIT_RETENTION_HOURS]);

        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM preorder_rate_limit
            WHERE hashed_ip = ? AND attempted_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)'
        );
        $stmt->execute([$hashedIp]);
        return (int) $stmt->fetchColumn() < self::SUBMITS_PER_IP_PER_HOUR; // true = allowed
    }

    public static function recordAttempt(string $hashedIp): void
    {
        $pdo = Database::getConnection();
        $pdo->prepare(
            'INSERT INTO preorder_rate_limit (hashed_ip) VALUES (?)'
        )->execute([$hashedIp]);
    }

    public static function logRejected(string $hashedIp, string $reason, ?string $email = null): void
    {
        $pdo = Database::getConnection();

        // Lazy cleanup
        $pdo->prepare(
            'DELETE FROM preorder_rejected_log WHERE rejected_at < DATE_SUB(NOW(), INTERVAL ? DAY)'
        )->execute([self::REJECTED_LOG_RETENTION_DAYS]);

        $pdo->prepare(
            'INSERT INTO preorder_rejected_log (hashed_ip, attempted_email, reason) VALUES (?, ?, ?)'
        )->execute([$hashedIp, $email, $reason]);
    } 
}
