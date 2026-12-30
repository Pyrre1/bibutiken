<?php

require_once __DIR__ . '/../Models/MailBatch.php';
require_once __DIR__ . '/../Models/PreOrder.php';
require_once __DIR__ . '/../Models/BlockedEmail.php';
require_once __DIR__ . '/OrderMailVars.php';
require_once __DIR__ . '/ErrorSummary.php';

/**
 * Sends the next part of an open mail batch. Safe to run twice at once: rows are claimed first.
 * Paced for the host's send cap: no mail goes out sooner than the send interval after the last one.
 */
final class BulkMailSender
{
    // One mail per part: the page waits the send interval between parts, and Avbryt stops within one mail
    public const BATCH_SIZE = 1;
    private const MS_PER_SECOND = 1000;
    // Footer and log role: order mail is about the season's winter feed order
    private const MAIL_ROLE = 'vinterfoder';

    /** @param int $sendIntervalSeconds config mail.send_interval_seconds; 0 turns pacing off */
    public function __construct(private MailService $mailer, private int $sendIntervalSeconds)
    {
    }

    /** Result of a part that sent nothing (create, cancel). */
    public const NOTHING_SENT = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'failed_orders' => [], 'throttled' => false];

    /**
     * throttled: too soon after the last mail, nothing was tried; wait msUntilNextSend() and ask again.
     * @return array{sent: int, failed: int, skipped: int, failed_orders: list<string>, throttled: bool} failed_orders: order numbers
     */
    public function sendNext(int $batchId, int $limit = self::BATCH_SIZE): array
    {
        $result = self::NOTHING_SENT;
        $batch  = MailBatch::find($batchId);
        if ($batch === null || $batch['open_type'] === null) {
            return $result;
        }
        // Server-side, so two tabs or quick no-JS clicks can't double the rate
        if ($this->msUntilNextSend() > 0) {
            $result['throttled'] = true;
            return $result;
        }
        // Paced: one mail per part, or the part itself would outrun the host's cap
        $limit = $this->sendIntervalSeconds > 0 ? min($limit, self::BATCH_SIZE) : $limit;

        $candidateIds = MailBatch::unclaimedOrderIds($batchId, $limit);
        $recipients   = PreOrder::getUndeliveredMailRecipientsByIds($candidateIds);

        foreach ($candidateIds as $orderId) {
            if (!MailBatch::claim($batchId, $orderId)) {
                continue; // another request has it
            }
            // A blocked address would fail and be retried forever: skip it like a picked-up order
            if (!isset($recipients[$orderId]) || BlockedEmail::isBlocked($recipients[$orderId]['customer_email'])) {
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

    /** 0 when a mail may go out now. Whole seconds from the database, so a wait can end up to 1 s early. */
    public function msUntilNextSend(): int
    {
        if ($this->sendIntervalSeconds <= 0) {
            return 0;
        }
        $elapsed = MailBatch::secondsSinceLastSend();
        if ($elapsed === null) {
            return 0;
        }
        return max(0, $this->sendIntervalSeconds - $elapsed) * self::MS_PER_SECOND;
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
