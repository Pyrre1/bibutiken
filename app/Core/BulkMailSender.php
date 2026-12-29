<?php

require_once __DIR__ . '/../Models/MailBatch.php';
require_once __DIR__ . '/../Models/PreOrder.php';
require_once __DIR__ . '/OrderMailVars.php';
require_once __DIR__ . '/ErrorSummary.php';

/** Sends the next part of an open mail batch. Safe to run twice at once: rows are claimed first. */
final class BulkMailSender
{
    public const BATCH_SIZE = 50;
    // Wait between parts, for a host send cap (BEFORE_LIVE.md). The page JS honours it.
    public const PART_PAUSE_MS = 0;
    // Footer and log role: order mail is about the season's winter feed order
    private const MAIL_ROLE = 'vinterfoder';

    public function __construct(private MailService $mailer)
    {
    }

    /** Result of a part that sent nothing (create, cancel). */
    public const NOTHING_SENT = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'failed_orders' => []];

    /** @return array{sent: int, failed: int, skipped: int, failed_orders: list<string>} failed_orders: order numbers */
    public function sendNext(int $batchId, int $limit = self::BATCH_SIZE): array
    {
        $result = self::NOTHING_SENT;
        $batch  = MailBatch::find($batchId);
        if ($batch === null || $batch['open_type'] === null) {
            return $result;
        }

        $candidateIds = MailBatch::unclaimedOrderIds($batchId, $limit);
        $recipients   = PreOrder::getUndeliveredMailRecipientsByIds($candidateIds);

        foreach ($candidateIds as $orderId) {
            if (!MailBatch::claim($batchId, $orderId)) {
                continue; // another request has it
            }
            if (!isset($recipients[$orderId])) {
                MailBatch::markSkipped($batchId, $orderId);
                $result['skipped']++;
                continue;
            }
            if ($this->sendOne($batch, $recipients[$orderId])) {
                MailBatch::markSent($batchId, $orderId, $batch['type']);
                $result['sent']++;
            } else {
                MailBatch::release($batchId, $orderId);
                $result['failed']++;
                $result['failed_orders'][] = $recipients[$orderId]['order_number'];
            }
        }

        MailBatch::finishIfDone($batchId);
        return $result;
    }

    private function sendOne(array $batch, array $recipient): bool
    {
        $varaHtml = implode('<br>', array_map('htmlspecialchars', explode("\n", $recipient['vara'])));
        $vars     = OrderMailVars::build($recipient['customer_name'], $recipient['vara'], $recipient['order_number'] ?? '');
        $bodyHtml = str_replace('{varor}', $varaHtml, nl2br(htmlspecialchars($batch['body'])));
        try {
            $this->mailer->send(
                $recipient['customer_email'],
                $recipient['customer_name'],
                $batch['subject'],
                $bodyHtml,
                $batch['body'],
                $vars,
                self::MAIL_ROLE,
                (int) $recipient['customer_id'],
                (int) $recipient['order_id']
            );
            return true;
        } catch (Throwable $e) {
            error_log('Mail batch ' . $batch['id'] . ' failed for order ' . $recipient['order_id'] . ': ' . ErrorSummary::forLog($e));
            return false;
        }
    }
}
