-- EcoLot LK Phase 4E-C: TEST-ONLY durable SMS outbox design.
-- DO NOT apply to ecolot_lk. Integration test creates an ecolot_test_* database.
-- Outbox is NOT yet atomic with Phase 4A provisioning; integration is disabled.
-- The activation code is authenticated-encrypted with a key held outside the DB.
CREATE TABLE IF NOT EXISTS `staff_activation_sms_outbox` (
  `dispatch_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `request_id` BIGINT UNSIGNED NOT NULL,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `activation_id` BIGINT UNSIGNED NOT NULL,
  `queued_by_admin_user_id` BIGINT UNSIGNED NOT NULL,
  `code_hash_snapshot` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `encrypted_code_b64` TEXT NOT NULL,
  `nonce_b64` CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `tag_b64` CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `state` ENUM('PENDING','CLAIMED','SENDING','ACCEPTED','REJECTED','UNKNOWN','CANCELLED') NOT NULL DEFAULT 'PENDING',
  `claim_receipt_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  `attempt_count` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `claimed_at` DATETIME NULL,
  `sending_at` DATETIME NULL,
  `finished_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`dispatch_id`),
  UNIQUE KEY `uq_staff_outbox_request_code` (`request_id`, `code_hash_snapshot`),
  UNIQUE KEY `uq_staff_outbox_claim` (`claim_receipt_hash`),
  KEY `idx_staff_outbox_state_created` (`state`, `created_at`),
  KEY `idx_staff_outbox_request_state` (`request_id`, `state`),
  CONSTRAINT `fk_staff_outbox_request` FOREIGN KEY (`request_id`)
    REFERENCES `staff_account_requests` (`request_id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_staff_outbox_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`user_id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_staff_outbox_token` FOREIGN KEY (`activation_id`)
    REFERENCES `staff_activation_tokens` (`activation_id`) ON UPDATE CASCADE ON DELETE RESTRICT,
  CONSTRAINT `fk_staff_outbox_admin` FOREIGN KEY (`queued_by_admin_user_id`)
    REFERENCES `administrators` (`user_id`) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
