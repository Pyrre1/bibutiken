-- 022: Double opt-in for the reminder form (finding 28b).
-- One row per address that was sent a confirmation link: at most one such mail per
-- address per ReminderConfirmation::RESEND_AFTER_DAYS, so the form can't be used to flood an inbox.
-- Stores HMAC(email), never the address: nobody has consented yet.
-- Rows older than the resend window are deleted on the next sign-up.

CREATE TABLE reminder_confirm_sent (
    email_hmac CHAR(64)  NOT NULL PRIMARY KEY,
    sent_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_sent_at (sent_at)
) ENGINE=InnoDB;
