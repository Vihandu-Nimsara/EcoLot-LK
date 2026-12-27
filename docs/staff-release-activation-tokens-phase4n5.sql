-- RELEASE REVIEW CANDIDATE ONLY. Do not apply to ecolot_lk without explicit approval.
-- Additive DDL; no IF NOT EXISTS: stop on existing tables/schema drift.
-- Apply in order after reviewed backup and prerequisite schema verification.
CREATE TABLE `staff_activation_tokens` (
    `activation_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_id` BIGINT UNSIGNED NOT NULL,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `code_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `consumed_at` DATETIME NULL,
    `attempt_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`activation_id`),
    UNIQUE KEY `uq_staff_activation_request` (`request_id`),
    UNIQUE KEY `uq_staff_activation_user` (`user_id`),
    UNIQUE KEY `uq_staff_activation_hash` (`code_hash`),
    KEY `idx_staff_activation_expiry` (`expires_at`),
    CONSTRAINT `fk_staff_activation_request`
      FOREIGN KEY (`request_id`) REFERENCES `staff_account_requests` (`request_id`)
      ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_staff_activation_user`
      FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
      ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
