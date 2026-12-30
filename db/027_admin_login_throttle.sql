-- Migration 027: admin login lockout per device (finding 43).
-- A browser that has logged in before carries a signed admin_device cookie and gets its own
-- failure counter ('device:<sha256 of its id>'); all other attempts share the 'unknown' counter.
-- So someone guessing can lock only themselves and other unknown devices, never the owner's device.
-- Replaces the per-account counter in admin_users, which let anyone lock the owner out.
-- Rows idle longer than LoginThrottle::PRUNE_AFTER_HOURS are deleted on the next attempt.

CREATE TABLE admin_login_throttle (
    bucket            VARCHAR(80)  NOT NULL PRIMARY KEY,
    failed_attempts   INT UNSIGNED NOT NULL DEFAULT 0,
    window_started_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

ALTER TABLE admin_users
    DROP COLUMN failed_attempts,
    DROP COLUMN locked_until;
