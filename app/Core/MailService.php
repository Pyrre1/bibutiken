<?php

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception as MailerException;

require_once __DIR__ . '/ErrorSummary.php';
require_once __DIR__ . '/UnsubscribeToken.php';
require_once __DIR__ . '/AnonymizedEmail.php';
require_once __DIR__ . '/../Models/BlockedEmail.php';

class MailService
{
    private const UNSUBSCRIBE_PATH = '/avregistrera';
    private const BLOCKED_RECIPIENT_LOG = '(spärrad adress)';
    private const ONE_CLICK_UNSUBSCRIBE_PATH = '/avregistrera/direkt';

    // PHPMailer's default is 300 s per SMTP command: one hanging mail would eat a whole bulk request
    private const SMTP_TIMEOUT_SECONDS = 30;
    /** Retention (130): who got which mail, kept 2 years. Public: the privacy policy prints it. */
    public const MAIL_LOG_RETENTION_YEARS = 2;
    /** Rows without customer are unconfirmed reminder sign-ups (143): no consent, so kept only until about the next order season. */
    public const UNLINKED_RETENTION_DAYS = 90;

    private array $config;
    private ?PHPMailer $phpMailer = null;

    public function __construct()
    {
        $this->config = require __DIR__ . '/../../config/config.php';
    }

    /**
     * Send an email.
     *
     * @param string      $toEmail
     * @param string      $toName
     * @param string      $subject
     * @param string      $bodyHtml
     * @param string      $bodyPlain
     * @param array       $vars         Substitution vars: ['namn' => '...', 'varor' => '...']
     * @param string|null $role         Role this mail targets (for unsubscribe link + log)
     * @param int|null    $customerId
     * @param int|null    $orderId
     * @return true
     * @throws RuntimeException on failure
     */
    public function send(
        string $toEmail,
        string $toName,
        string $subject,
        string $bodyHtml,
        string $bodyPlain,
        array  $vars = [],
        ?string $role = null,
        ?int $customerId = null,
        ?int $orderId = null
    ): true {
        // 1. Substitute placeholders in subject and body
        $subject    = self::substitute($subject,       $vars);

        // Safety net: an anonymized customer whose role is ticked again by mistake gets nothing
        if (AnonymizedEmail::isAnonymized($toEmail)) {
            $error = 'Anonymiserad adress, inget mejl skickat';
            $this->log($toEmail, $subject, $role, $customerId, $orderId, false, $error);
            throw new RuntimeException('Mailfel: ' . $error);
        }
        // The owner blocked this address on the person's request (141); the log must not name it either
        if (BlockedEmail::isBlocked($toEmail)) {
            $error = 'Spärrad adress, inget mejl skickat';
            $this->log(self::BLOCKED_RECIPIENT_LOG, $subject, $role, $customerId, $orderId, false, $error);
            throw new RuntimeException('Mailfel: ' . $error);
        }

        $bodyHtml   = self::substituteHtml($bodyHtml,  $vars);
        $bodyPlain  = self::substitute($bodyPlain,     $vars);

        // 2. Append unsubscribe footer
        if ($role !== null && $customerId !== null) {
            $footerHtml  = $this->buildFooterHtml($customerId, $role);
            $footerPlain = $this->buildFooterPlain($customerId, $role);
            $bodyHtml   .= $footerHtml;
            $bodyPlain  .= $footerPlain;
        }

        // 3. Send via PHPMailer, reusing this instance's SMTP connection
        try {
            $mail = $this->preparedPhpMailer();
            $cfg  = $this->config['mail'];
            $mail->addAddress($toEmail, $toName);
            $mail->addReplyTo($cfg['contact_email'], $cfg['from_name']);
            if ($role !== null && $customerId !== null) {
                $this->addOneClickUnsubscribeHeaders($mail, $customerId, $role);
            }

            $mail->Subject = $subject;
            $mail->Body    = $bodyHtml;
            $mail->AltBody = $bodyPlain;

            $mail->send();

            $this->log($toEmail, $subject, $role, $customerId, $orderId, true, null);

            return true;

        } catch (MailerException $e) {
            // Setup failures (e.g. a bad From in config) throw before ErrorInfo is set
            $error = $this->phpMailer?->ErrorInfo ?: $e->getMessage();
            // A failed SMTP transaction can leave the kept-alive session mid-command
            $this->phpMailer?->getSMTPInstance()->reset();
            $this->log($toEmail, $subject, $role, $customerId, $orderId, false, $error);
            throw new RuntimeException('Mailfel: ' . $error);
        }
    }

    public function __destruct()
    {
        $this->phpMailer?->smtpClose();
    }

    /**
     * One PHPMailer per MailService, connection kept open (SMTPKeepAlive): a bulk batch sends
     * many mails without a new SMTP login each. Per-mail fields are cleared before every send,
     * also after a failed one, so nothing leaks into the next mail.
     */
    private function preparedPhpMailer(): PHPMailer
    {
        if ($this->phpMailer === null) {
            $this->phpMailer = $this->newPhpMailer();
        }
        $mail = $this->phpMailer;
        $mail->clearAllRecipients();
        $mail->clearReplyTos();
        $mail->clearCustomHeaders();
        $mail->clearAttachments();
        return $mail;
    }

    private function newPhpMailer(): PHPMailer
    {
        $cfg  = $this->config['mail'];
        $mail = new PHPMailer(true);

        $mail->isSMTP();
        $mail->Host          = $cfg['smtp_host'];
        $mail->Port          = $cfg['smtp_port'];
        $mail->CharSet       = 'UTF-8';
        $mail->SMTPKeepAlive = true;
        $mail->Timeout       = self::SMTP_TIMEOUT_SECONDS;

        // Mailpit (local dev) needs no auth or encryption
        if ($cfg['smtp_host'] === 'mailpit') {
            $mail->SMTPAuth   = false;
            $mail->SMTPSecure = '';
        } else {
            $mail->SMTPAuth   = true;
            $mail->Username   = $cfg['smtp_user'];
            $mail->Password   = $cfg['smtp_pass'];
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        }

        $mail->setFrom($cfg['from_email'], $cfg['from_name']);
        $mail->isHTML(true);
        return $mail;
    }

    // ─────────────────────────────────────────────
    // Placeholder substitution
    // ─────────────────────────────────────────────

    /** For HTML bodies: values may come from customers, so they are escaped. */
    public static function substituteHtml(string $html, array $vars): string
    {
        $escapedVars = array_map(
            fn($value) => nl2br(htmlspecialchars((string) $value)),
            $vars
        );
        return self::substitute($html, $escapedVars);
    }

    /** For subject and plain text only: values are NOT escaped. */
    public static function substitute(string $text, array $vars): string
    {
        foreach ($vars as $key => $value) {
            $text = str_replace('{' . $key . '}', (string) $value, $text);
        }
        return $text;
    }

    // ─────────────────────────────────────────────
    // Unsubscribe footer
    // ─────────────────────────────────────────────

    private function unsubscribeUrl(int $customerId, string $role, string $path = self::UNSUBSCRIBE_PATH): string
    {
        $token = UnsubscribeToken::sign($customerId, $role, $this->config['mail']['secret_key']);
        return $this->config['app']['url'] . $path . '?id=' . $customerId . '&roll=' . urlencode($role) . '&token=' . $token;
    }

    /**
     * RFC 8058: lets Gmail/Outlook show their own unsubscribe button, which POSTs
     * "List-Unsubscribe=One-Click" to the URL. Mailbox providers also rank bulk
     * mail without these headers lower.
     */
    private function addOneClickUnsubscribeHeaders(PHPMailer $mail, int $customerId, string $role): void
    {
        $url = $this->unsubscribeUrl($customerId, $role, self::ONE_CLICK_UNSUBSCRIBE_PATH);
        $mail->addCustomHeader('List-Unsubscribe', '<' . $url . '>');
        $mail->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
    }

    private function buildFooterPlain(int $customerId, string $role): string
    {
        $url = $this->unsubscribeUrl($customerId, $role);
        return "\n\n---\n"
            . "Du får det här mejlet för att du har gjort en föranmälan hos Strängnäs Biredskap.\n"
            . "Om du klickar på länken nedan tas du bort från den här typen av mejl.\n"
            . "Mejl om en beställning du redan har gjort, till exempel när varorna har kommit,\n"
            . "får du ändå.\n\n"
            . "Avregistrera mig från dessa mejl:\n"
            . $url . "\n";
    }

    private function buildFooterHtml(int $customerId, string $role): string
    {
        $url = htmlspecialchars($this->unsubscribeUrl($customerId, $role));
        return '<br><br><hr style="border:none;border-top:1px solid #ccc;margin:24px 0">'
            . '<p style="font-size:13px;color:#666;">'
            . 'Du får det här mejlet för att du har gjort en föranmälan hos Strängnäs Biredskap.<br>'
            . 'Om du klickar på länken nedan tas du bort från den här typen av mejl.<br>'
            . 'Mejl om en beställning du redan har gjort, till exempel när varorna har kommit, får du ändå.'
            . '</p>'
            . '<p><a href="' . $url . '" style="color:#666;font-size:13px;">Avregistrera mig från dessa mejl</a></p>';
    }

    // ─────────────────────────────────────────────
    // Mail log
    // ─────────────────────────────────────────────

    private function log(
        string  $recipient,
        string  $subject,
        ?string $role,
        ?int    $customerId,
        ?int    $orderId,
        bool    $success,
        ?string $errorMsg
    ): void {
        try {
            $db  = Database::getConnection();
            $sql = 'INSERT INTO mail_log
                        (recipient, subject, role, customer_id, order_id, success, error_msg)
                    VALUES
                        (:recipient, :subject, :role, :customer_id, :order_id, :success, :error_msg)';

            $stmt = $db->prepare($sql);
            $stmt->execute([
                ':recipient'   => $recipient,
                ':subject'     => $subject,
                ':role'        => $role,
                ':customer_id' => $customerId,
                ':order_id'    => $orderId,
                ':success'     => $success ? 1 : 0,
                ':error_msg'   => $errorMsg,
            ]);
            self::pruneLog($db);
        } catch (PDOException $e) {
            // Log failure must never crash the app — silently ignore
            error_log('MailService::log failed (SQLSTATE ' . $e->getCode() . '): ' . ErrorSummary::forLog($e));
        }
    }

    /** Lazy cleanup on every logged send, like the other logs: no cron on one.com. */
    private static function pruneLog(PDO $db): void
    {
        $db->prepare('DELETE FROM mail_log WHERE sent_at < DATE_SUB(NOW(), INTERVAL ? YEAR)')
            ->execute([self::MAIL_LOG_RETENTION_YEARS]);
        $db->prepare('DELETE FROM mail_log WHERE customer_id IS NULL AND sent_at < DATE_SUB(NOW(), INTERVAL ? DAY)')
            ->execute([self::UNLINKED_RETENTION_DAYS]);
    }
}