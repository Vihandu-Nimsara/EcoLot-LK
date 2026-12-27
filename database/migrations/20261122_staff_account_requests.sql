-- EcoLot LK — staff application intake only.
-- Review and back up your database before applying. This migration does NOT create staff accounts.
-- MariaDB 10.4+ / MySQL-compatible InnoDB.

CREATE TABLE IF NOT EXISTS `staff_account_requests` (
    `request_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `source_system` ENUM('GOOGLE_FORMS_CSV') NOT NULL DEFAULT 'GOOGLE_FORMS_CSV',
    `source_response_key` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `submitted_at` DATETIME NOT NULL,
    `full_name` VARCHAR(120) NOT NULL,
    `email` VARCHAR(255) NOT NULL,
    `mobile_number` VARCHAR(20) NOT NULL,
    `requested_role` ENUM('MUNICIPAL_OFFICER', 'COLLECTOR') NOT NULL,
    `organization_name` VARCHAR(180) NOT NULL,
    `employee_reference` VARCHAR(120) NOT NULL,
    `request_status` ENUM('PENDING', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
    `reviewed_by_admin_user_id` BIGINT UNSIGNED NULL,
    `reviewed_at` DATETIME NULL,
    `review_note` VARCHAR(500) NULL,
    `created_user_id` BIGINT UNSIGNED NULL,
    `sms_delivery_status` ENUM('NOT_QUEUED', 'QUEUED', 'SENT', 'FAILED') NOT NULL DEFAULT 'NOT_QUEUED',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`request_id`),
    UNIQUE KEY `uq_staff_requests_source_response` (`source_response_key`),
    KEY `idx_staff_requests_status_date` (`request_status`, `submitted_at`),
    KEY `idx_staff_requests_role_status` (`requested_role`, `request_status`),
    KEY `idx_staff_requests_mobile` (`mobile_number`),
    CONSTRAINT `fk_staff_requests_review_admin`
        FOREIGN KEY (`reviewed_by_admin_user_id`) REFERENCES `administrators` (`user_id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_staff_requests_created_user`
        FOREIGN KEY (`created_user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
