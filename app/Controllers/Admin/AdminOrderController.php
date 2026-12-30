<?php

class AdminOrderController
{
    // One part is one mail (BulkMailSender::BATCH_SIZE); covers the SMTP timeout a few times over
    private const BULK_SEND_TIME_LIMIT_SECONDS = 120;
    private const MS_PER_SECOND = 1000;
    private const HTTP_FORBIDDEN = 403;
    private const HTTP_CONFLICT = 409;
    private const HTTP_UNPROCESSABLE = 422;

    public static function index(): void
    {
        require_once __DIR__ . '/../../Models/PreOrder.php';
        require_once __DIR__ . '/../../Models/Product.php';
        require_once __DIR__ . '/../../Models/Settings.php';
        require_once __DIR__ . '/../../Models/Customer.php';
        require_once __DIR__ . '/../../Models/MailBatch.php';
        require_once __DIR__ . '/../../Models/MailTemplate.php';
        require_once __DIR__ . '/../../Core/MailService.php';
        require_once __DIR__ . '/../../Core/BulkMailSender.php';
        require_once __DIR__ . '/../../Core/RequestInput.php';

        Auth::requireLogin();

        $message = null;
        $error   = null;
        $action  = RequestInput::string($_POST, 'action');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if (!Security::validateCsrf($_POST['csrf_token'] ?? null)) {
                $error = 'Ogiltig begäran, försök igen.';
                if (self::wantsJson()) {
                    // A fetch must see the failure, not a 200 page with an error in it (65)
                    self::respondJson(self::HTTP_FORBIDDEN, ['ok' => false, 'error' => 'Ogiltig begäran. Ladda om sidan och försök igen.']);
                    return;
                }
            } else {
                $orderId = RequestInput::int($_POST, 'order_id');
                $itemId  = RequestInput::int($_POST, 'item_id');

                if ($action === 'set_delivered') {
                    PreOrder::setDelivered($orderId, RequestInput::string($_POST, 'delivered') === '1');
                    $message = 'Leveransstatus uppdaterad.';
                    if (self::wantsJson()) {
                        self::respondJson(200, ['ok' => true]);
                        return;
                    }

                } elseif ($action === 'set_manual_status') {
                    PreOrder::setManualWorkStatus($itemId, RequestInput::string($_POST, 'status'));
                    $message = 'Hanteringsstatus uppdaterad.';

                } elseif ($action === 'update_order_item') {
                    $productId = RequestInput::int($_POST, 'product_id');
                    $quantity  = RequestInput::int($_POST, 'quantity');
                    if ($productId > 0 && $quantity > 0) {
                        PreOrder::updateOrderItem($itemId, $productId, $quantity);
                        $message = 'Orderrad uppdaterad.';
                    } else {
                        $error = 'Ogiltigt produkt eller antal.';
                    }

                } elseif ($action === 'delete_order_item') {
                    PreOrder::deleteOrderItem($itemId);
                    $message = 'Orderrad borttagen.';

                } elseif ($action === 'add_order_item') {
                    $productId = RequestInput::int($_POST, 'product_id');
                    $quantity  = RequestInput::int($_POST, 'quantity');
                    if ($orderId > 0 && $productId > 0 && $quantity > 0) {
                        PreOrder::addOrderItem($orderId, $productId, $quantity);
                        $message = 'Produkt tillagd i order.';
                    } else {
                        $error = 'Ogiltigt produkt eller antal.';
                    }

                } elseif ($action === 'toggle_preorder') {
                    $current = Settings::get('preorder_enabled', '1');
                    Settings::set('preorder_enabled', $current === '1' ? '0' : '1');
                    $msg = urlencode('Förbeställningsformulär ' . ($current === '1' ? 'dolt' : 'aktiverat') . '.');
                    header('Location: /admin/ordrar?filter=' . urlencode(RequestInput::string($_GET, 'filter', 'all')) . '&msg=' . $msg);
                    exit;

                } elseif ($action === 'get_recipient_count') {
                    // AJAX — returns JSON recipient count for modal preview
                    $type             = RequestInput::string($_POST, 'mail_type', 'info');
                    $minDays          = RequestInput::int($_POST, 'min_days', PreOrder::DEFAULT_DAYS_BETWEEN_MAILS);
                    $excludeSent      = RequestInput::string($_POST, 'exclude_sent', '1') === '1';
                    if ($type === 'reminder') {
                        // Too few days: sending is refused, so nobody would receive it
                        $recipients = $minDays < PreOrder::MIN_DAYS_BETWEEN_MAILS
                            ? []
                            : PreOrder::getReminderMailRecipients($minDays);
                    } else {
                        $recipients = PreOrder::getInfoMailRecipients($excludeSent);
                    }
                    $preview = null;
                    if (!empty($recipients)) {
                        $first   = $recipients[0];
                        $preview = [
                            'namn'  => $first['customer_name'],
                            'vara'  => $first['vara'],
                            'ordernr' => $first['order_number'] ?? '',
                        ];
                    }
                    self::respondJson(200, ['ok' => true, 'count' => count($recipients), 'preview' => $preview]);
                    return;

                } elseif ($action === 'send_info_mail') {
                    $excludeSent = isset($_POST['exclude_sent']);
                    $subject     = trim(RequestInput::string($_POST, 'mail_subject'));
                    $body        = trim(RequestInput::string($_POST, 'mail_body'));

                    if (empty($subject) || empty($body)) {
                        $error = 'Ämne och brödtext krävs.';
                    } else {
                        $recipients = PreOrder::getInfoMailRecipients($excludeSent);
                        $error = self::startMailBatch(MailBatch::TYPE_ARRIVAL, $subject, $body, $recipients);
                    }
                    // null: startMailBatch created the batch and answered
                    if ($error === null || self::answeredMailError($error)) return;

                } elseif ($action === 'send_reminder_mail') {
                    $minDays    = RequestInput::int($_POST, 'min_days', PreOrder::DEFAULT_DAYS_BETWEEN_MAILS);
                    $subject    = trim(RequestInput::string($_POST, 'mail_subject'));
                    $body       = trim(RequestInput::string($_POST, 'mail_body'));

                    if ($minDays < PreOrder::MIN_DAYS_BETWEEN_MAILS) {
                        $error = 'Minsta antal dagar mellan mejlen är ' . PreOrder::MIN_DAYS_BETWEEN_MAILS . '.';
                    } elseif (empty($subject) || empty($body)) {
                        $error = 'Ämne och brödtext krävs.';
                    } else {
                        $recipients = PreOrder::getReminderMailRecipients($minDays);
                        $error = self::startMailBatch(MailBatch::TYPE_REMINDER, $subject, $body, $recipients);
                    }
                    // null: startMailBatch created the batch and answered
                    if ($error === null || self::answeredMailError($error)) return;

                } elseif ($action === 'continue_mail_batch') {
                    $batchId = RequestInput::int($_POST, 'batch_id');
                    $batch   = MailBatch::find($batchId);
                    if ($batch === null || $batch['open_type'] === null) {
                        $error = 'Utskicket är redan klart eller avbrutet.';
                        if (self::answeredMailError($error, self::HTTP_CONFLICT)) return;
                    } else {
                        self::answerBatchPart($batchId);
                        return;
                    }

                } elseif ($action === 'cancel_mail_batch') {
                    $batchId = RequestInput::int($_POST, 'batch_id');
                    // A part in flight stops at its next mail: claim() refuses rows of a closed batch
                    MailBatch::cancel($batchId);
                    if (self::wantsJson()) {
                        $progress = self::batchProgress($batchId, BulkMailSender::NOTHING_SENT);
                        if ($progress === null) {
                            self::respondJson(self::HTTP_CONFLICT, ['ok' => false, 'error' => 'Utskicket finns inte.']);
                        } else {
                            self::respondJson(200, ['ok' => true] + $progress);
                        }
                        return;
                    }
                    self::redirectWithMessage('Utskicket avbröts. Resten skickas inte.');

                } elseif ($action === 'delete_order') {
                    $confirmNumber = trim(RequestInput::string($_POST, 'confirm_order_number'));
                    $confirmName   = trim(RequestInput::string($_POST, 'confirm_customer_name'));
                    $order         = PreOrder::getOrderWithItems($orderId);
                    if (!$order) {
                        $error = 'Order hittades inte.';
                    } elseif (
                        strtoupper($confirmNumber) !== strtoupper($order['order_number']) ||
                        mb_strtolower($confirmName) !== mb_strtolower($order['customer_name'])
                    ) {
                        $error = 'Ordernummer eller namn stämmer inte — ordern togs inte bort.';
                    } else {
                        PreOrder::deleteOrder($orderId);
                        $message = "Order {$order['order_number']} borttagen.";
                    }
                }
            }
        }

        $filter = RequestInput::string($_GET, 'filter', 'all');
        $orders = PreOrder::getAllOrders();
        $orders = array_filter($orders, function($o) use ($filter) {
            if ($filter === 'pending')    return !$o['is_delivered'];
            if ($filter === 'delivered')  return  $o['is_delivered'];
            if ($filter === 'manual')     return  $o['has_manual_work'];
            if ($filter === 'manual_any') return  $o['has_any_manual_item'];
            return true;
        });

        $summary         = PreOrder::getOrderSummaryByProduct();
        $stats           = PreOrder::getOrderStats();
        $preorderEnabled = Settings::get('preorder_enabled', '1') === '1';
        $openMailBatches = array_filter([
            MailBatch::findOpen(MailBatch::TYPE_ARRIVAL),
            MailBatch::findOpen(MailBatch::TYPE_REMINDER),
        ]);

        if (!$message && isset($_GET['msg'])) {
            $message = RequestInput::string($_GET, 'msg');
        }

        $detailOrder = null;
        $allProducts = Product::getAllProducts();
        if (isset($_GET['order'])) {
            $detailOrder = PreOrder::getOrderWithItems(RequestInput::int($_GET, 'order'));
        }

        // Compose modals start from the system templates
        $arrivalTemplate  = MailTemplate::findBySystemKey(MailTemplate::KEY_ARRIVAL);
        $reminderTemplate = MailTemplate::findBySystemKey(MailTemplate::KEY_REMINDER);

        $pageTitle    = 'Beställningar';
        $activePage   = 'orders';
        $extraScripts = ['/assets/js/admin-orders.js'];
        $extraStyles  = ['/assets/css/admin-orders.css', '/assets/css/admin-modal.css'];

        require __DIR__ . '/../../Views/admin/_header.php';
        require __DIR__ . '/../../Views/admin/ordrar.php';
        require __DIR__ . '/../../Views/admin/_footer.php';
    }
    
    /**
     * Creates the batch and answers with its first part, or returns the error to show.
     * @param list<array> $recipients
     */
    private static function startMailBatch(string $type, string $subject, string $body, array $recipients): ?string
    {
        if (empty($recipients)) {
            return 'Inga mottagare matchade filtren.';
        }
        $batchId = MailBatch::create($type, $subject, $body, array_map('intval', array_column($recipients, 'order_id')));
        if ($batchId === null) {
            return 'Ett utskick av samma sort pågår redan. Fortsätt eller avbryt det först.';
        }
        if (self::wantsJson()) {
            // Create only: the page shows "0 av N" and its Avbryt button at once, then sends every part
            self::respondJson(200, ['ok' => true] + self::batchProgress($batchId, BulkMailSender::NOTHING_SENT));
            return null;
        }
        self::answerBatchPart($batchId);
        return null;
    }

    /** A fetch gets the error as JSON (true: response sent); a plain form shows it on the page. */
    private static function answeredMailError(string $error, int $status = self::HTTP_UNPROCESSABLE): bool
    {
        if (!self::wantsJson()) {
            return false;
        }
        self::respondJson($status, ['ok' => false, 'error' => $error]);
        return true;
    }

    /** Sends one part. The page JS starts the next part itself; without JS the banner offers "Fortsätt". */
    private static function answerBatchPart(int $batchId): void
    {
        $progress = self::sendBatchPart($batchId);
        if (self::wantsJson()) {
            self::respondJson(200, ['ok' => true] + $progress);
            return;
        }
        self::redirectWithMessage(self::progressMessage($progress));
    }

    private static function sendBatchPart(int $batchId): array
    {
        // A closed tab or a second click must not kill the part mid-send
        ignore_user_abort(true);
        // Hosts may forbid raising it (returns false); the batch then resumes on the next part
        set_time_limit(self::BULK_SEND_TIME_LIMIT_SECONDS);

        $sender = self::bulkMailSender();
        $result = $sender->sendNext($batchId);
        return self::batchProgress($batchId, $result, $sender->msUntilNextSend());
    }

    private static function bulkMailSender(): BulkMailSender
    {
        return new BulkMailSender(new MailService(), self::sendIntervalSeconds());
    }

    private static function sendIntervalSeconds(): int
    {
        $config = require __DIR__ . '/../../../config/config.php';
        return $config['mail']['send_interval_seconds'];
    }

    /**
     * This part's result plus the batch totals, or null for an unknown batch.
     * sent/skipped: this part; batch_sent/batch_skipped: the whole batch so far. pause_ms: wait before the next part. interval_ms: pace per mail, for the page's time estimate.
     * @param array{sent: int, failed: int, skipped: int, failed_orders: list<string>, throttled: bool} $partResult
     * @return array{batch_id: int, sent: int, failed: int, skipped: int, failed_orders: list<string>, throttled: bool, done: int, batch_sent: int, batch_skipped: int, total: int, remaining: int, finished: bool, cancelled: bool, pause_ms: int, interval_ms: int}|null
     */
    private static function batchProgress(int $batchId, array $partResult, int $pauseMs = 0): ?array
    {
        $batch = MailBatch::find($batchId);
        if ($batch === null) {
            return null;
        }
        return $partResult + [
            'batch_id'      => $batchId,
            'done'          => (int) $batch['sent_count'] + (int) $batch['skipped_count'],
            'batch_sent'    => (int) $batch['sent_count'],
            'batch_skipped' => (int) $batch['skipped_count'],
            'total'         => (int) $batch['total_count'],
            'remaining'     => (int) $batch['unclaimed_count'],
            'finished'      => $batch['finished_at'] !== null,
            'cancelled'     => $batch['cancelled_at'] !== null,
            'pause_ms'      => $pauseMs,
            'interval_ms'   => self::sendIntervalSeconds() * self::MS_PER_SECOND,
        ];
    }

    private static function progressMessage(array $progress): string
    {
        if ($progress['throttled']) {
            $seconds = (int) ceil($progress['pause_ms'] / self::MS_PER_SECOND);
            return "För tätt inpå förra mejlet. Vänta {$seconds} s och klicka \"Fortsätt utskick\" igen.";
        }
        // Whole batch, not this click: after a resume the part alone would understate it
        if ($progress['finished']) {
            return self::batchSentText($progress);
        }
        $message = "Skickat {$progress['done']} av {$progress['total']}.";
        if ($progress['failed'] > 0) {
            $message .= ' Gick inte att skicka: ' . implode(', ', $progress['failed_orders']) . '.';
        }
        if (!$progress['cancelled']) {
            $message .= " {$progress['remaining']} kvar: klicka \"Fortsätt utskick\".";
        }
        return $message;
    }

    private static function batchSentText(array $progress): string
    {
        $message = "Skickat till {$progress['batch_sent']} kunder.";
        if ($progress['batch_skipped'] > 0) {
            $message .= " {$progress['batch_skipped']} hoppades över (redan hämtade).";
        }
        return $message;
    }

    private static function wantsJson(): bool
    {
        return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
    }

    private static function respondJson(int $status, array $body): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode($body, JSON_THROW_ON_ERROR);
    }

    /** Post/Redirect/Get: F5 after a send reloads the page instead of posting again. */
    private static function redirectWithMessage(string $message): never
    {
        header('Location: /admin/ordrar?msg=' . urlencode($message), true, 303);
        exit;
    }

public static function exportCsv(): void
    {
        require_once __DIR__ . '/../../Core/RequestInput.php';

        Auth::requireLogin();

        error_reporting(E_ALL & ~E_DEPRECATED);

        $type = RequestInput::string($_GET, 'type', 'all');
        if (!in_array($type, ['all', 'unpicked'])) $type = 'all';

        $labels   = ['all' => 'alla-ordrar', 'unpicked' => 'ej-hamtat'];
        $filename = 'ordrar-' . $labels[$type] . '-' . date('Y-m-d') . '.csv';

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');
        self::writeOrdersCsv($out, $type);
        fclose($out);
        exit;
    }

    /**
     * Writes the order timeline CSV. A stream, not php://output, so it can be tested.
     * @param resource $out
     */
    public static function writeOrdersCsv($out, string $type): void
    {
        require_once __DIR__ . '/../../Core/OrderMailStatus.php';
        require_once __DIR__ . '/../../Models/PreOrder.php';

        $pdo = Database::getConnection();

        if ($type === 'unpicked') {
            $stmt = $pdo->query(
                'SELECT o.id, o.order_number, o.created_at, o.is_delivered,
                        o.info_sent_at, o.paminnelse_sent_at, o.reminders_count,
                        c.name AS customer_name, c.email AS customer_email
                FROM pre_orders o
                JOIN customers c ON c.id = o.customer_id
                WHERE o.is_delivered = 0
                ORDER BY o.created_at ASC'
            );
        } else {
            $stmt = $pdo->query(
                'SELECT o.id, o.order_number, o.created_at, o.is_delivered,
                        c.name AS customer_name, c.email AS customer_email
                FROM pre_orders o
                JOIN customers c ON c.id = o.customer_id
                ORDER BY o.created_at ASC'
            );
        }
        $orders   = $stmt->fetchAll();
        $orderIds = array_column($orders, 'id');

        $trackedProducts = [];
        $trackedStmt     = $pdo->query(
            'SELECT DISTINCT l.product_id, p.name
            FROM lagersaldo l
            JOIN products p ON p.id = l.product_id
            ORDER BY p.sort_order ASC'
        );
        foreach ($trackedStmt->fetchAll() as $tp) {
            $trackedProducts[(int)$tp['product_id']] = $tp['name'];
        }

        $itemsByOrder = [];
        if (!empty($orderIds) && !empty($trackedProducts)) {
            $oPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
            $pPlaceholders = implode(',', array_keys($trackedProducts));
            $itemStmt      = $pdo->prepare(
                "SELECT i.pre_order_id, i.product_id, i.quantity,
                        i.actual_price_ore, i.actual_price_note
                FROM pre_order_items i
                WHERE i.pre_order_id IN ($oPlaceholders)
                    AND i.product_id IN ($pPlaceholders)"
            );
            $itemStmt->execute($orderIds);
            foreach ($itemStmt->fetchAll() as $item) {
                $itemsByOrder[(int)$item['pre_order_id']][(int)$item['product_id']] = $item;
            }
        }

        $saldoEvents     = [];
        $localSaleEvents = [];
        if (!empty($trackedProducts)) {
            $pidList   = implode(',', array_keys($trackedProducts));
            $saldoStmt = $pdo->query(
                "SELECT product_id, quantity, restocked_at AS event_date, calculated_price_ore
                FROM lagersaldo
                WHERE product_id IN ($pidList)
                ORDER BY restocked_at ASC, created_at ASC"
            );
            $saldoEvents = $saldoStmt->fetchAll();

            $lsStmt = $pdo->query(
                "SELECT product_id, quantity, sold_at AS event_date, calculated_price_ore, kind
                FROM local_sales
                WHERE product_id IN ($pidList)
                ORDER BY sold_at ASC, created_at ASC"
            );
            $localSaleEvents = $lsStmt->fetchAll();
        }

        $timeline = [];
        foreach ($orders as $o) {
            $timeline[] = ['sort_date' => $o['created_at'],               'type' => 'order',      'data' => $o];
        }
        foreach ($saldoEvents as $s) {
            $timeline[] = ['sort_date' => $s['event_date'] . ' 00:00:00', 'type' => 'restock',    'data' => $s];
        }
        foreach ($localSaleEvents as $ls) {
            $timeline[] = ['sort_date' => $ls['event_date'] . ' 00:00:01', 'type' => 'local_sale', 'data' => $ls];
        }
        usort($timeline, fn($a, $b) => strcmp($a['sort_date'], $b['sort_date']));

        fwrite($out, "\xEF\xBB\xBF");

        $col4header = $type === 'unpicked' ? 'E-post'     : 'Namn';
        $col5header = $type === 'unpicked' ? 'Mejlstatus' : 'Orderstatus';
        $headers    = ['Datum', 'Händelse', 'Ordernummer', $col4header, $col5header];
        foreach ($trackedProducts as $pname) {
            $headers[] = mb_substr($pname, 0, 8) . '…';
        }
        fputcsv($out, $headers, ';', '"', '');

        foreach ($timeline as $row) {
            $rowType = $row['type'];
            $data    = $row['data'];
            $cols    = [];

            if ($rowType === 'order') {
                $orderId   = (int)$data['id'];
                $date      = date('Y-m-d', strtotime($data['created_at']));
                if ($type === 'unpicked') {
                    $col5value = OrderMailStatus::label(
                        $data['info_sent_at'],
                        (int)$data['reminders_count'],
                        $data['paminnelse_sent_at']
                    );
                    $col4value = $data['customer_email'];
                } else {
                    $col5value = $data['is_delivered'] ? 'Hämtad' : 'Ej hämtad';
                    $col4value = $data['customer_name'];
                }
                $cols = [$date, 'Beställning', $data['order_number'], $col4value, $col5value];
                foreach (array_keys($trackedProducts) as $pid) {
                    $item   = $itemsByOrder[$orderId][$pid] ?? null;
                    $cols[] = self::formatProductCell($item);
                }

            } elseif ($rowType === 'restock') {
                $date  = $data['event_date'];
                $pid   = (int)$data['product_id'];
                $kr    = number_format($data['calculated_price_ore'] / 100, 2, ',', '');
                $cols  = [$date, 'Lagerpåfyllning', '', '', ''];
                foreach (array_keys($trackedProducts) as $tpid) {
                    $cols[] = $tpid === $pid ? "{$data['quantity']} st à {$kr}kr" : '';
                }

            } elseif ($rowType === 'local_sale') {
                $date  = $data['event_date'];
                $pid   = (int)$data['product_id'];
                $isWriteOff = $data['kind'] === PreOrder::KIND_WRITE_OFF;
                $cols  = [$date, $isWriteOff ? 'Svinn' : 'Butiksförsäljning', '', '', ''];
                foreach (array_keys($trackedProducts) as $tpid) {
                    if ($tpid === $pid && $isWriteOff) {
                        // No price: a write-off has no sale (161).
                        $cols[] = "{$data['quantity']} st (svinn)";
                    } elseif ($tpid === $pid) {
                        $kr     = $data['calculated_price_ore'] !== null
                            ? ' à ' . number_format($data['calculated_price_ore'] / 100, 2, ',', '') . 'kr'
                            : '';
                        $cols[] = "{$data['quantity']} st (butik){$kr}";
                    } else {
                        $cols[] = '';
                    }
                }
            }

            fputcsv($out, $cols, ';', '"', '');
        }
    }

    private static function formatProductCell(?array $item): string
    {
        if (!$item) return '';
        $qty = (int)$item['quantity'];
        if ($item['actual_price_note'] !== null) return $item['actual_price_note'];
        if ($item['actual_price_ore']  !== null) {
            $kr = number_format($item['actual_price_ore'] / 100, 2, ',', '');
            return "{$qty} st à {$kr}kr";
        }
        return "{$qty} st à okänt pris";
    }
}