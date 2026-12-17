-- 019: Admin login attempt log. Never stores the password.
-- username is NULL when it matches no admin account (it may be a password typed in the wrong field).
-- Rows older than LoginLog::RETENTION_DAYS are deleted on insert.

CREATE TABLE admin_login_log (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    attempted_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    username      VARCHAR(50) NULL,
    ip            VARCHAR(45) NOT NULL,
    forwarded_for VARCHAR(255) NULL,
    result        ENUM('success','wrong_password','locked','unknown_user','csrf') NOT NULL,
    INDEX idx_attempted_at (attempted_at)
) ENGINE=InnoDB;
