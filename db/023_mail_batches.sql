-- 023: Bulk arrival/reminder mail as resumable batches (finding 58).
-- A batch stores the text and a snapshot of its recipient orders. Each admin click sends the
-- next few unsent rows; a row is claimed atomically before its mail goes out, so a double click,
-- a second tab or a killed request never mails the same order twice within a batch.
-- open_type is the batch type while open and NULL once finished or cancelled: the UNIQUE key
-- then allows only one open batch per type (NULLs never collide).

CREATE TABLE mail_batches (
    id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type         VARCHAR(20)  NOT NULL,
    open_type    VARCHAR(20)  NULL DEFAULT NULL,
    subject      VARCHAR(500) NOT NULL,
    body         TEXT         NOT NULL,
    created_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    finished_at  TIMESTAMP    NULL DEFAULT NULL,
    cancelled_at TIMESTAMP    NULL DEFAULT NULL,
    UNIQUE KEY uniq_open_type (open_type)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE mail_batch_orders (
    batch_id   INT UNSIGNED NOT NULL,
    order_id   INT          NOT NULL,
    claimed_at TIMESTAMP    NULL DEFAULT NULL,
    sent_at    TIMESTAMP    NULL DEFAULT NULL,
    skipped_at TIMESTAMP    NULL DEFAULT NULL,
    PRIMARY KEY (batch_id, order_id),
    CONSTRAINT fk_mail_batch_orders_batch FOREIGN KEY (batch_id) REFERENCES mail_batches (id) ON DELETE CASCADE,
    CONSTRAINT fk_mail_batch_orders_order FOREIGN KEY (order_id) REFERENCES pre_orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
