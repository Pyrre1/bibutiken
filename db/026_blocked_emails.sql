-- Migration 026: owner-kept block list (finding 141). A person who objects to mail (GDPR Art. 21)
-- is never mailed again and can't be signed up or ordered for by someone else.
-- Stores HMAC(email), never the address: kept only to honour the objection.
-- Rows are added and removed by the owner only; the reason notes when and why the person asked.

CREATE TABLE blocked_emails (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    email_hmac CHAR(64)     NOT NULL UNIQUE,
    reason     VARCHAR(255) NOT NULL,
    created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;
