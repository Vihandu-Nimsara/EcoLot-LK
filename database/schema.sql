-- EcoLot LK database schema
-- Target: MariaDB 10.4+ / MySQL-compatible InnoDB

CREATE DATABASE IF NOT EXISTS `ecolot_lk`
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE `ecolot_lk`;

SET NAMES utf8mb4;
SET time_zone = '+05:30';

-- =========================================================
-- Identity and access
-- =========================================================

CREATE TABLE IF NOT EXISTS `users` (
    `user_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `full_name` VARCHAR(120) NOT NULL,
    `mobile_number` VARCHAR(20) NOT NULL,
    `email` VARCHAR(255) NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` ENUM('ADMIN', 'PUBLIC_USER', 'MUNICIPAL_OFFICER', 'COLLECTOR', 'RECYCLER') NOT NULL,
    `account_status` ENUM('PENDING', 'ACTIVE', 'SUSPENDED', 'DISABLED') NOT NULL DEFAULT 'PENDING',
    `mobile_verified_at` DATETIME NULL,
    `must_change_password` BOOLEAN NOT NULL DEFAULT FALSE,
    `auth_version` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `created_by_admin_user_id` BIGINT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`),
    UNIQUE KEY `uq_users_mobile_number` (`mobile_number`),
    UNIQUE KEY `uq_users_email` (`email`),
    KEY `idx_users_role_status` (`role`, `account_status`),
    CONSTRAINT `fk_users_created_by_user`
        FOREIGN KEY (`created_by_admin_user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `chk_users_mobile_number`
        CHECK (`mobile_number` REGEXP '^[0-9+][0-9 -]{6,18}$')
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `administrators` (
    `user_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`user_id`),
    CONSTRAINT `fk_administrators_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `municipal_officers` (
    `user_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`user_id`),
    CONSTRAINT `fk_municipal_officers_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `collectors` (
    `user_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`user_id`),
    CONSTRAINT `fk_collectors_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `mobile_verification_otps` (
    `otp_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` BIGINT UNSIGNED NOT NULL,
    `purpose` ENUM('REGISTRATION', 'PASSWORD_RESET') NOT NULL DEFAULT 'REGISTRATION',
    `otp_hash` VARCHAR(255) NOT NULL,
    `expires_at` DATETIME NOT NULL,
    `attempt_count` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `sent_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `verified_at` DATETIME NULL,
    `invalidated_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`otp_id`),
    KEY `idx_otp_user_purpose_state` (
        `user_id`,
        `purpose`,
        `verified_at`,
        `invalidated_at`
    ),
    KEY `idx_otp_user_purpose_sent` (`user_id`, `purpose`, `sent_at`),
    CONSTRAINT `fk_mobile_otps_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- Zones and public profiles
-- =========================================================

CREATE TABLE IF NOT EXISTS `postal_code_areas` (
    `postal_area_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `postal_code` VARCHAR(10) NOT NULL,
    `area_name` VARCHAR(120) NOT NULL,
    `area_status` ENUM('ACTIVE', 'INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    PRIMARY KEY (`postal_area_id`),
    UNIQUE KEY `uq_postal_code_areas_postal_code` (`postal_code`),
    UNIQUE KEY `uq_postal_code_areas_name` (`area_name`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `public_profiles` (
    `user_id` BIGINT UNSIGNED NOT NULL,
    `postal_area_id` BIGINT UNSIGNED NOT NULL,
    `address` VARCHAR(500) NOT NULL,
    `latitude` DECIMAL(10,7) NULL,
    `longitude` DECIMAL(10,7) NULL,
    PRIMARY KEY (`user_id`),
    KEY `idx_public_profiles_postal_area` (`postal_area_id`),
    CONSTRAINT `fk_public_profiles_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_public_profiles_postal_area`
        FOREIGN KEY (`postal_area_id`) REFERENCES `postal_code_areas` (`postal_area_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `authorized_recyclers` (
    `user_id` BIGINT UNSIGNED NOT NULL,
    `company_name` VARCHAR(180) NOT NULL,
    `business_address` VARCHAR(500) NOT NULL,
    `district` VARCHAR(100) NOT NULL,
    `verification_status` ENUM('PENDING', 'VERIFIED', 'REJECTED', 'SUSPENDED') NOT NULL DEFAULT 'PENDING',
    `reviewed_by_admin_user_id` BIGINT UNSIGNED NULL,
    `reviewed_at` DATETIME NULL,
    `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `review_note` VARCHAR(500) NULL,
    PRIMARY KEY (`user_id`),
    UNIQUE KEY `uq_authorized_recyclers_company_name` (`company_name`),
    KEY `idx_recyclers_verification_status` (`verification_status`),
    CONSTRAINT `fk_authorized_recyclers_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_authorized_recyclers_reviewed_by_admin`
        FOREIGN KEY (`reviewed_by_admin_user_id`) REFERENCES `administrators` (`user_id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT `chk_recycler_verification_audit`
        CHECK (
            (`verification_status` = 'PENDING'
                AND `reviewed_by_admin_user_id` IS NULL
                AND `reviewed_at` IS NULL
                AND `review_note` IS NULL)
            OR
            (`verification_status` = 'VERIFIED'
                AND `reviewed_by_admin_user_id` IS NOT NULL
                AND `reviewed_at` IS NOT NULL)
            OR
            (`verification_status` IN ('REJECTED', 'SUSPENDED')
                AND `reviewed_by_admin_user_id` IS NOT NULL
                AND `reviewed_at` IS NOT NULL
                AND `review_note` IS NOT NULL)
        )
) ENGINE=InnoDB;

-- =========================================================
-- Audit trail
-- =========================================================

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `audit_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `actor_user_id` BIGINT UNSIGNED NULL,
    `action_type` VARCHAR(100) NOT NULL,
    `entity_type` VARCHAR(100) NOT NULL,
    `entity_id` BIGINT UNSIGNED NULL,
    `details` TEXT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`audit_id`),
    KEY `idx_audit_logs_actor_created` (`actor_user_id`, `created_at`),
    KEY `idx_audit_logs_entity` (`entity_type`, `entity_id`),
    KEY `idx_audit_logs_created_at` (`created_at`),
    CONSTRAINT `fk_audit_logs_actor_user`
        FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`user_id`)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB;

-- =========================================================
-- Catalogue and risk rules
-- =========================================================

CREATE TABLE IF NOT EXISTS `waste_categories` (
    `category_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `category_name` VARCHAR(120) NOT NULL,
    `description` VARCHAR(500) NULL,
    `category_status` ENUM('ACTIVE', 'INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    PRIMARY KEY (`category_id`),
    UNIQUE KEY `uq_waste_categories_name` (`category_name`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `e_waste_items` (
    `waste_item_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `category_id` BIGINT UNSIGNED NOT NULL,
    `item_name` VARCHAR(160) NOT NULL,
    `collection_status` ENUM('ACCEPTED', 'REVIEW_REQUIRED', 'DO_NOT_COLLECT') NOT NULL DEFAULT 'ACCEPTED',
    `default_risk_level` ENUM('LOW', 'MEDIUM', 'HIGH') NOT NULL DEFAULT 'LOW',
    `item_status` ENUM('ACTIVE', 'INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    PRIMARY KEY (`waste_item_id`),
    UNIQUE KEY `uq_e_waste_items_category_name` (`category_id`, `item_name`),
    KEY `idx_e_waste_items_collection_policy` (`collection_status`, `default_risk_level`),
    CONSTRAINT `fk_e_waste_items_category`
        FOREIGN KEY (`category_id`) REFERENCES `waste_categories` (`category_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `risk_rules` (
    `risk_rule_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `waste_item_id` BIGINT UNSIGNED NOT NULL,
    `condition_type` ENUM('WORKING', 'DAMAGED', 'UNKNOWN') NOT NULL,
    `risk_level` ENUM('LOW', 'MEDIUM', 'HIGH') NOT NULL,
    `action_note` VARCHAR(500) NOT NULL,
    `rule_status` ENUM('ACTIVE', 'INACTIVE') NOT NULL DEFAULT 'ACTIVE',
    PRIMARY KEY (`risk_rule_id`),
    UNIQUE KEY `uq_risk_rules_item_condition` (`waste_item_id`, `condition_type`),
    CONSTRAINT `fk_risk_rules_waste_item`
        FOREIGN KEY (`waste_item_id`) REFERENCES `e_waste_items` (`waste_item_id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

-- =========================================================
-- Campaigns, schedules, assignments and vehicles
-- =========================================================

CREATE TABLE IF NOT EXISTS `monthly_campaigns` (
    `campaign_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `created_by_officer_user_id` BIGINT UNSIGNED NOT NULL,
    `campaign_name` VARCHAR(180) NOT NULL,
    `campaign_month` DATE NOT NULL COMMENT 'Store the first day of the campaign month',
    `campaign_status` ENUM('OPEN', 'CLOSED') NOT NULL DEFAULT 'OPEN',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`campaign_id`),
    UNIQUE KEY `uq_monthly_campaigns_month` (`campaign_month`),
    CONSTRAINT `fk_monthly_campaigns_officer`
        FOREIGN KEY (`created_by_officer_user_id`) REFERENCES `municipal_officers` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `chk_monthly_campaigns_first_day`
        CHECK (DAYOFMONTH(`campaign_month`) = 1)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `area_collection_schedules` (
    `schedule_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `campaign_id` BIGINT UNSIGNED NOT NULL,
    `postal_area_id` BIGINT UNSIGNED NOT NULL,
    `created_by_officer_user_id` BIGINT UNSIGNED NOT NULL,
    `collection_date` DATE NOT NULL,
    `request_cutoff_at` DATETIME NOT NULL,
    `request_capacity` INT UNSIGNED NOT NULL,
    `schedule_status` ENUM(
        'PLANNED', 'OPEN', 'CLOSED', 'ASSIGNED', 'IN_PROGRESS',
        'COLLECTION_SUBMITTED', 'COMPLETED', 'CANCELLED'
    ) NOT NULL DEFAULT 'PLANNED',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`schedule_id`),
    UNIQUE KEY `uq_schedules_campaign_area_date` (`campaign_id`, `postal_area_id`, `collection_date`),
    KEY `idx_schedules_date_status` (`collection_date`, `schedule_status`),
    CONSTRAINT `fk_schedules_campaign`
        FOREIGN KEY (`campaign_id`) REFERENCES `monthly_campaigns` (`campaign_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_schedules_postal_area`
        FOREIGN KEY (`postal_area_id`) REFERENCES `postal_code_areas` (`postal_area_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_schedules_created_by_officer`
        FOREIGN KEY (`created_by_officer_user_id`) REFERENCES `municipal_officers` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `chk_schedules_capacity`
        CHECK (`request_capacity` > 0),
    CONSTRAINT `chk_schedules_cutoff`
        CHECK (`request_cutoff_at` < `collection_date`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `vehicles` (
    `vehicle_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `vehicle_number` VARCHAR(30) NOT NULL,
    `vehicle_type` VARCHAR(100) NOT NULL,
    `availability_status` ENUM('AVAILABLE', 'MAINTENANCE', 'RETIRED') NOT NULL DEFAULT 'AVAILABLE',
    PRIMARY KEY (`vehicle_id`),
    UNIQUE KEY `uq_vehicles_number` (`vehicle_number`)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `schedule_assignments` (
    `assignment_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `schedule_id` BIGINT UNSIGNED NOT NULL,
    `collector_user_id` BIGINT UNSIGNED NOT NULL,
    `vehicle_id` BIGINT UNSIGNED NULL,
    `assigned_by_officer_user_id` BIGINT UNSIGNED NOT NULL,
    `assigned_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `unassigned_at` DATETIME NULL,
    PRIMARY KEY (`assignment_id`),
    KEY `idx_schedule_assignments_schedule_active` (`schedule_id`, `unassigned_at`),
    KEY `idx_schedule_assignments_collector_active` (`collector_user_id`, `unassigned_at`),
    KEY `idx_schedule_assignments_vehicle_active` (`vehicle_id`, `unassigned_at`),
    CONSTRAINT `fk_schedule_assignments_schedule`
        FOREIGN KEY (`schedule_id`) REFERENCES `area_collection_schedules` (`schedule_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_schedule_assignments_collector`
        FOREIGN KEY (`collector_user_id`) REFERENCES `collectors` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_schedule_assignments_vehicle`
        FOREIGN KEY (`vehicle_id`) REFERENCES `vehicles` (`vehicle_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_schedule_assignments_officer`
        FOREIGN KEY (`assigned_by_officer_user_id`) REFERENCES `municipal_officers` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `chk_schedule_assignments_period`
        CHECK (`unassigned_at` IS NULL OR `unassigned_at` > `assigned_at`)
) ENGINE=InnoDB;

-- =========================================================
-- Requests and feedback
-- =========================================================

CREATE TABLE IF NOT EXISTS `e_waste_requests` (
    `request_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `public_user_id` BIGINT UNSIGNED NOT NULL,
    `schedule_id` BIGINT UNSIGNED NOT NULL,
    `pickup_address` VARCHAR(500) NOT NULL,
    `request_status` ENUM('SUBMITTED', 'PENDING_REVIEW', 'APPROVED', 'REJECTED', 'CANCELLED', 'COMPLETED') NOT NULL DEFAULT 'SUBMITTED',
    `risk_review_status` ENUM('NOT_REQUIRED', 'PENDING', 'APPROVED', 'REJECTED') NOT NULL DEFAULT 'NOT_REQUIRED',
    `reviewed_by_officer_user_id` BIGINT UNSIGNED NULL,
    `review_note` VARCHAR(500) NULL,
    `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reviewed_at` DATETIME NULL,
    PRIMARY KEY (`request_id`),
    KEY `idx_requests_user_status` (`public_user_id`, `request_status`),
    KEY `idx_requests_schedule_status` (`schedule_id`, `request_status`),
    KEY `idx_requests_risk_review` (`risk_review_status`),
    CONSTRAINT `fk_requests_public_profile`
        FOREIGN KEY (`public_user_id`) REFERENCES `public_profiles` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_requests_schedule`
        FOREIGN KEY (`schedule_id`) REFERENCES `area_collection_schedules` (`schedule_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_requests_reviewed_by_officer`
        FOREIGN KEY (`reviewed_by_officer_user_id`) REFERENCES `municipal_officers` (`user_id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT `chk_requests_review_audit`
        CHECK (
            (`risk_review_status` IN ('NOT_REQUIRED', 'PENDING') AND `reviewed_by_officer_user_id` IS NULL AND `reviewed_at` IS NULL)
            OR
            (`risk_review_status` IN ('APPROVED', 'REJECTED') AND `reviewed_by_officer_user_id` IS NOT NULL AND `reviewed_at` IS NOT NULL)
        )
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `request_items` (
    `request_item_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `request_id` BIGINT UNSIGNED NOT NULL,
    `waste_item_id` BIGINT UNSIGNED NOT NULL,
    `quantity` INT UNSIGNED NOT NULL,
    `estimated_weight_kg` DECIMAL(10,3) UNSIGNED NULL,
    `item_condition` ENUM('WORKING', 'DAMAGED', 'UNKNOWN') NOT NULL,
    `condition_note` VARCHAR(500) NULL,
    `applied_risk_level` ENUM('LOW', 'MEDIUM', 'HIGH') NOT NULL,
    PRIMARY KEY (`request_item_id`),
    KEY `idx_request_items_request` (`request_id`),
    KEY `idx_request_items_waste_item` (`waste_item_id`),
    KEY `idx_request_items_risk` (`applied_risk_level`),
    CONSTRAINT `fk_request_items_request`
        FOREIGN KEY (`request_id`) REFERENCES `e_waste_requests` (`request_id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_request_items_waste_item`
        FOREIGN KEY (`waste_item_id`) REFERENCES `e_waste_items` (`waste_item_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `chk_request_items_quantity`
        CHECK (`quantity` > 0),
    CONSTRAINT `chk_request_items_weight`
        CHECK (`estimated_weight_kg` IS NULL OR `estimated_weight_kg` > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `complaint_feedback` (
    `feedback_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `public_user_id` BIGINT UNSIGNED NOT NULL,
    `request_id` BIGINT UNSIGNED NULL,
    `feedback_type` ENUM('COMPLAINT', 'SUGGESTION', 'COMPLIMENT') NOT NULL,
    `message` TEXT NOT NULL,
    `feedback_status` ENUM('OPEN', 'IN_REVIEW', 'RESOLVED', 'CLOSED') NOT NULL DEFAULT 'OPEN',
    `officer_response` TEXT NULL,
    `reviewed_by_officer_user_id` BIGINT UNSIGNED NULL,
    `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reviewed_at` DATETIME NULL,
    PRIMARY KEY (`feedback_id`),
    KEY `idx_feedback_public_user` (`public_user_id`),
    KEY `idx_feedback_request` (`request_id`),
    KEY `idx_feedback_status` (`feedback_status`),
    CONSTRAINT `fk_feedback_public_profile`
        FOREIGN KEY (`public_user_id`) REFERENCES `public_profiles` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_feedback_request`
        FOREIGN KEY (`request_id`) REFERENCES `e_waste_requests` (`request_id`)
        ON UPDATE CASCADE ON DELETE SET NULL,
    CONSTRAINT `fk_feedback_reviewed_by_officer`
        FOREIGN KEY (`reviewed_by_officer_user_id`) REFERENCES `municipal_officers` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

-- =========================================================
-- Recycler qualifications
-- =========================================================

CREATE TABLE IF NOT EXISTS `recycler_licenses` (
    `license_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `recycler_user_id` BIGINT UNSIGNED NOT NULL,
    `license_number` VARCHAR(100) NOT NULL,
    `expiry_date` DATE NOT NULL,
    `license_status` ENUM('PENDING', 'VALID', 'REJECTED', 'EXPIRED', 'REVOKED') 
    NOT NULL DEFAULT 'PENDING',
    `document_path` VARCHAR(500) NULL,
    `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    -- Administrator review metadata
    `reviewed_by_admin_user_id` BIGINT UNSIGNED NULL,
    `reviewed_at` DATETIME NULL,
    `review_note` VARCHAR(500) NULL,
    PRIMARY KEY (`license_id`),
    UNIQUE KEY `uq_recycler_licenses_number` (`license_number`),
    KEY `idx_recycler_licenses_eligibility` (`recycler_user_id`, `license_status`, `expiry_date`),
    KEY `idx_recycler_licenses_reviewer` (`reviewed_by_admin_user_id`),
    CONSTRAINT `fk_recycler_licenses_recycler`
        FOREIGN KEY (`recycler_user_id`)
        REFERENCES `authorized_recyclers` (`user_id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,
    CONSTRAINT `fk_recycler_licenses_reviewed_by_admin`
        FOREIGN KEY (`reviewed_by_admin_user_id`)
        REFERENCES `administrators` (`user_id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `recycler_capabilities` (
    `recycler_user_id` BIGINT UNSIGNED NOT NULL,
    `category_id` BIGINT UNSIGNED NOT NULL,
    `can_handle_high_risk` BOOLEAN NOT NULL DEFAULT FALSE,
    `capability_status` ENUM(
        'PENDING',
        'APPROVED',
        'REJECTED',
        'SUSPENDED'
    ) NOT NULL DEFAULT 'PENDING',

    -- Administrator review metadata
    `reviewed_by_admin_user_id` BIGINT UNSIGNED NULL,
    `reviewed_at` DATETIME NULL,
    `review_note` VARCHAR(500) NULL,

    PRIMARY KEY (`recycler_user_id`, `category_id`),

    KEY `idx_recycler_capabilities_category` (
        `category_id`,
        `capability_status`
    ),

    KEY `idx_recycler_capabilities_reviewer` (
        `reviewed_by_admin_user_id`
    ),

    CONSTRAINT `fk_recycler_capabilities_recycler`
        FOREIGN KEY (`recycler_user_id`)
        REFERENCES `authorized_recyclers` (`user_id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    CONSTRAINT `fk_recycler_capabilities_category`
        FOREIGN KEY (`category_id`)
        REFERENCES `waste_categories` (`category_id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    CONSTRAINT `fk_recycler_capabilities_reviewer`
        FOREIGN KEY (`reviewed_by_admin_user_id`)
        REFERENCES `administrators` (`user_id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT

) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `recycler_authorized_activities` (
    `activity_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `recycler_user_id` BIGINT UNSIGNED NOT NULL,

    `activity_type` ENUM(
        'COLLECTION',
        'TRANSPORTATION',
        'STORAGE',
        'RECOVERY',
        'RECYCLING',
        'DISPOSAL'
    ) NOT NULL,

    `activity_status` ENUM(
        'PENDING',
        'APPROVED',
        'REJECTED',
        'SUSPENDED'
    ) NOT NULL DEFAULT 'PENDING',

    -- Administrator review metadata
    `reviewed_by_admin_user_id` BIGINT UNSIGNED NULL,
    `reviewed_at` DATETIME NULL,
    `review_note` VARCHAR(500) NULL,

    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,

    PRIMARY KEY (`activity_id`),

    UNIQUE KEY `uq_recycler_authorized_activity` (
        `recycler_user_id`,
        `activity_type`
    ),

    KEY `idx_recycler_authorized_activities_status` (
        `activity_status`
    ),

    KEY `idx_recycler_authorized_activities_reviewer` (
        `reviewed_by_admin_user_id`
    ),

    CONSTRAINT `fk_recycler_authorized_activities_recycler`
        FOREIGN KEY (`recycler_user_id`)
        REFERENCES `authorized_recyclers` (`user_id`)
        ON UPDATE CASCADE
        ON DELETE CASCADE,

    CONSTRAINT `fk_recycler_authorized_activities_reviewer`
        FOREIGN KEY (`reviewed_by_admin_user_id`)
        REFERENCES `administrators` (`user_id`)
        ON UPDATE CASCADE
        ON DELETE RESTRICT

) ENGINE=InnoDB;

-- =========================================================
-- Collection and whole-schedule verification
-- =========================================================

CREATE TABLE IF NOT EXISTS `schedule_collections` (
    `schedule_collection_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `schedule_id` BIGINT UNSIGNED NOT NULL,
    `submitted_by_collector_user_id` BIGINT UNSIGNED NOT NULL,
    `verification_status` ENUM('DRAFT', 'PENDING', 'VERIFIED', 'REJECTED') NOT NULL DEFAULT 'PENDING',
    `submitted_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    `verified_by_officer_user_id` BIGINT UNSIGNED NULL,
    `verified_at` DATETIME NULL,
    `verification_note` VARCHAR(500) NULL,
    PRIMARY KEY (`schedule_collection_id`),
    UNIQUE KEY `uq_schedule_collections_schedule` (`schedule_id`),
    KEY `idx_schedule_collections_verification` (`verification_status`),
    CONSTRAINT `fk_schedule_collections_schedule`
        FOREIGN KEY (`schedule_id`) REFERENCES `area_collection_schedules` (`schedule_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_schedule_collections_collector`
        FOREIGN KEY (`submitted_by_collector_user_id`) REFERENCES `collectors` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_schedule_collections_officer`
        FOREIGN KEY (`verified_by_officer_user_id`) REFERENCES `municipal_officers` (`user_id`)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT `chk_schedule_collections_verification_audit`
        CHECK (
            (`verification_status` = 'DRAFT' AND `submitted_at` IS NULL AND `verified_by_officer_user_id` IS NULL AND `verified_at` IS NULL)
            OR
            (`verification_status` = 'PENDING' AND `submitted_at` IS NOT NULL AND `verified_by_officer_user_id` IS NULL AND `verified_at` IS NULL)
            OR
            (`verification_status` IN ('VERIFIED', 'REJECTED') AND `verified_by_officer_user_id` IS NOT NULL AND `verified_at` IS NOT NULL)
        )
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `collection_records` (
    `collection_record_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `schedule_collection_id` BIGINT UNSIGNED NOT NULL,
    `request_id` BIGINT UNSIGNED NOT NULL,
    `pickup_result` ENUM('COLLECTED', 'PARTIAL', 'NOT_COLLECTED') NOT NULL,
    `pickup_attempted_at` DATETIME NOT NULL,
    `collector_note` VARCHAR(500) NULL,
    PRIMARY KEY (`collection_record_id`),
    UNIQUE KEY `uq_collection_records_request` (`request_id`),
    KEY `idx_collection_records_schedule_collection` (`schedule_collection_id`),
    KEY `idx_collection_records_result` (`pickup_result`),
    CONSTRAINT `fk_collection_records_schedule_collection`
        FOREIGN KEY (`schedule_collection_id`) REFERENCES `schedule_collections` (`schedule_collection_id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_collection_records_request`
        FOREIGN KEY (`request_id`) REFERENCES `e_waste_requests` (`request_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `collection_record_items` (
    `record_item_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `collection_record_id` BIGINT UNSIGNED NOT NULL,
    `request_item_id` BIGINT UNSIGNED NOT NULL,
    `actual_quantity` INT UNSIGNED NOT NULL,
    `actual_weight_kg` DECIMAL(10,3) UNSIGNED NULL,
    `actual_condition` ENUM('WORKING', 'DAMAGED', 'UNKNOWN') NULL,
    `item_result` ENUM('COLLECTED', 'PARTIAL', 'NOT_COLLECTED') NOT NULL,
    `notes` VARCHAR(500) NULL,
    `actual_risk_level` ENUM('LOW', 'MEDIUM', 'HIGH') NULL,
    PRIMARY KEY (`record_item_id`),
    UNIQUE KEY `uq_collection_record_items_request_item` (`request_item_id`),
    KEY `idx_collection_record_items_record` (`collection_record_id`),
    KEY `idx_collection_record_items_result` (`item_result`),
    KEY `idx_collection_record_items_risk` (`actual_risk_level`),
    CONSTRAINT `fk_collection_record_items_record`
        FOREIGN KEY (`collection_record_id`) REFERENCES `collection_records` (`collection_record_id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_collection_record_items_request_item`
        FOREIGN KEY (`request_item_id`) REFERENCES `request_items` (`request_item_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `chk_collection_record_items_values`
        CHECK (
            (
                `item_result` = 'NOT_COLLECTED'
                AND `actual_quantity` = 0
                AND (`actual_weight_kg` IS NULL OR `actual_weight_kg` = 0)
                AND `actual_condition` IS NULL
                AND `actual_risk_level` IS NULL
            )
            OR
            (
                `item_result` IN ('COLLECTED', 'PARTIAL')
                AND `actual_quantity` > 0
                AND `actual_weight_kg` IS NOT NULL
                AND `actual_weight_kg` > 0
                AND `actual_condition` IS NOT NULL
                AND `actual_risk_level` IS NOT NULL
            )
        )
) ENGINE=InnoDB;

-- =========================================================
-- E-Lots, bidding and handover
-- =========================================================

CREATE TABLE IF NOT EXISTS `e_lots` (
    `e_lot_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `lot_code` VARCHAR(30) NOT NULL,
    `created_by_collector_user_id` BIGINT UNSIGNED NOT NULL,
    `category_id` BIGINT UNSIGNED NOT NULL,
    `title` VARCHAR(180) NOT NULL,
    `lot_status` ENUM(
        'DRAFT', 'PENDING_VERIFICATION', 'REJECTED', 'OPEN_FOR_BIDDING',
        'AWARDED', 'COMPLETED', 'CANCELLED'
    ) NOT NULL DEFAULT 'DRAFT',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `verified_by_officer_user_id` BIGINT UNSIGNED NULL,
    `verification_note` VARCHAR(500) NULL,
    `verified_at` DATETIME NULL,
    `bidding_open_at` DATETIME NULL,
    `bidding_close_at` DATETIME NULL,
    PRIMARY KEY (`e_lot_id`),
    UNIQUE KEY `uq_e_lots_code` (`lot_code`),
    KEY `idx_e_lots_category_status` (`category_id`, `lot_status`),
    KEY `idx_e_lots_bidding_window` (`bidding_open_at`, `bidding_close_at`),
    CONSTRAINT `fk_e_lots_collector`
        FOREIGN KEY (`created_by_collector_user_id`) REFERENCES `collectors` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_e_lots_category`
        FOREIGN KEY (`category_id`) REFERENCES `waste_categories` (`category_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_e_lots_verified_by_officer`
        FOREIGN KEY (`verified_by_officer_user_id`) REFERENCES `municipal_officers` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `chk_e_lots_bidding_window`
        CHECK (
            `bidding_open_at` IS NULL
            OR `bidding_close_at` IS NULL
            OR `bidding_close_at` > `bidding_open_at`
        )
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `e_lot_items` (
    `record_item_id` BIGINT UNSIGNED NOT NULL,
    `e_lot_id` BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (`record_item_id`),
    KEY `idx_e_lot_items_lot` (`e_lot_id`),
    CONSTRAINT `fk_e_lot_items_record_item`
        FOREIGN KEY (`record_item_id`) REFERENCES `collection_record_items` (`record_item_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_e_lot_items_lot`
        FOREIGN KEY (`e_lot_id`) REFERENCES `e_lots` (`e_lot_id`)
        ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `recycler_bids` (
    `bid_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `e_lot_id` BIGINT UNSIGNED NOT NULL,
    `recycler_user_id` BIGINT UNSIGNED NOT NULL,
    `bid_amount` DECIMAL(14,2) UNSIGNED NOT NULL,
    `bid_status` ENUM('SUBMITTED', 'WINNING', 'REJECTED', 'WITHDRAWN') NOT NULL DEFAULT 'SUBMITTED',
    `submitted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reviewed_by_officer_user_id` BIGINT UNSIGNED NULL,
    `reviewed_at` DATETIME NULL,
    PRIMARY KEY (`bid_id`),
    UNIQUE KEY `uq_recycler_bids_lot_recycler` (`e_lot_id`, `recycler_user_id`),
    KEY `idx_recycler_bids_lot_status` (`e_lot_id`, `bid_status`),
    KEY `idx_recycler_bids_recycler` (`recycler_user_id`),
    CONSTRAINT `fk_recycler_bids_lot`
        FOREIGN KEY (`e_lot_id`) REFERENCES `e_lots` (`e_lot_id`)
        ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT `fk_recycler_bids_recycler`
        FOREIGN KEY (`recycler_user_id`) REFERENCES `authorized_recyclers` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_recycler_bids_reviewed_by_officer`
        FOREIGN KEY (`reviewed_by_officer_user_id`) REFERENCES `municipal_officers` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `chk_recycler_bids_amount`
        CHECK (`bid_amount` > 0)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS `handover_records` (
    `winning_bid_id` BIGINT UNSIGNED NOT NULL,
    `handover_status` ENUM('PENDING', 'SCHEDULED', 'COMPLETED', 'CANCELLED') NOT NULL DEFAULT 'PENDING',
    `handover_date` DATETIME NULL,
    `recorded_by_officer_user_id` BIGINT UNSIGNED NOT NULL,
    `remarks` VARCHAR(500) NULL,
    PRIMARY KEY (`winning_bid_id`),
    CONSTRAINT `fk_handover_records_winning_bid`
        FOREIGN KEY (`winning_bid_id`) REFERENCES `recycler_bids` (`bid_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `fk_handover_records_officer`
        FOREIGN KEY (`recorded_by_officer_user_id`) REFERENCES `municipal_officers` (`user_id`)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT `chk_handover_completion_date`
        CHECK (`handover_status` <> 'COMPLETED' OR `handover_date` IS NOT NULL)
) ENGINE=InnoDB;

-- =========================================================
-- Cross-table business rules
-- =========================================================

-- Initial Admin review only. No existing rows are changed or granted scope.
CREATE TABLE IF NOT EXISTS recycler_license_scopes (
    scope_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    license_id BIGINT UNSIGNED NOT NULL,
    category_id BIGINT UNSIGNED NOT NULL,
    activity_type ENUM('COLLECTION','TRANSPORTATION','STORAGE','RECOVERY','RECYCLING','DISPOSAL') NOT NULL,
    covers_high_risk BOOLEAN NOT NULL DEFAULT FALSE,
    authorization_basis ENUM('EPL','SWML','EPL_AND_SWML','OTHER') NOT NULL,
    waste_description VARCHAR(500) NOT NULL,
    waste_code VARCHAR(120) NULL,
    evidence_reference VARCHAR(500) NOT NULL,
    licence_conditions VARCHAR(1000) NOT NULL,
    license_number VARCHAR(100) NOT NULL,
    expiry_date DATE NOT NULL,
    document_path VARCHAR(500) NOT NULL,
    document_sha256 CHAR(64) NOT NULL,
    scope_status ENUM('PENDING','VERIFIED','REJECTED') NOT NULL DEFAULT 'PENDING',
    proposed_by_admin_user_id BIGINT UNSIGNED NOT NULL,
    proposed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_by_admin_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(500) NULL,
    active_scope TINYINT GENERATED ALWAYS AS (CASE WHEN scope_status IN ('PENDING','VERIFIED') THEN 1 ELSE NULL END) STORED,
    UNIQUE KEY uq_scope_document (license_id, category_id, activity_type, covers_high_risk, document_sha256, active_scope),
    KEY idx_scope_lookup (license_id, category_id, activity_type, scope_status),
    CONSTRAINT fk_scope_license FOREIGN KEY (license_id) REFERENCES recycler_licenses(license_id),
    CONSTRAINT fk_scope_category FOREIGN KEY (category_id) REFERENCES waste_categories(category_id),
    CONSTRAINT fk_scope_proposer FOREIGN KEY (proposed_by_admin_user_id) REFERENCES administrators(user_id),
    CONSTRAINT fk_scope_reviewer FOREIGN KEY (reviewed_by_admin_user_id) REFERENCES administrators(user_id),
    CONSTRAINT chk_scope_decision CHECK (
        (scope_status='PENDING' AND reviewed_by_admin_user_id IS NULL AND reviewed_at IS NULL AND review_note IS NULL)
        OR (scope_status IN ('VERIFIED','REJECTED') AND reviewed_by_admin_user_id IS NOT NULL AND reviewed_at IS NOT NULL AND review_note IS NOT NULL AND CHAR_LENGTH(TRIM(review_note))>0)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Also support the earlier Phase 1 table definition without changing decision rows.
-- Existing duplicate active scopes must be reconciled explicitly, never delete history here.
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_license_scopes' AND COLUMN_NAME='active_scope'), 'DO 0', 'ALTER TABLE recycler_license_scopes ADD COLUMN active_scope TINYINT GENERATED ALWAYS AS (CASE WHEN scope_status IN (''PENDING'',''VERIFIED'') THEN 1 ELSE NULL END) STORED');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_license_scopes' AND INDEX_NAME='uq_scope_document'), 'DO 0', 'ALTER TABLE recycler_license_scopes ADD UNIQUE INDEX uq_scope_document (license_id, category_id, activity_type, covers_high_risk, document_sha256, active_scope)');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;

-- Apply after 20261116_recycler_initial_scope.sql. No legacy rows are selected or granted scope.
-- Pause review writes and compare existing definitions before applying. DDL auto-commits on MySQL and MariaDB.
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_licenses' AND INDEX_NAME='uq_license_owner_identity'), 'DO 0', 'ALTER TABLE recycler_licenses ADD UNIQUE INDEX uq_license_owner_identity (license_id, recycler_user_id)');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='authorized_recyclers' AND COLUMN_NAME='current_license_id'), 'DO 0', 'ALTER TABLE authorized_recyclers ADD COLUMN current_license_id BIGINT UNSIGNED NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='authorized_recyclers' AND INDEX_NAME='idx_recycler_current_license'), 'DO 0', 'ALTER TABLE authorized_recyclers ADD INDEX idx_recycler_current_license (current_license_id, user_id)');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @foundation_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='authorized_recyclers' AND CONSTRAINT_NAME='fk_recycler_current_license'),
    'DO 0',
    'ALTER TABLE authorized_recyclers ADD CONSTRAINT fk_recycler_current_license FOREIGN KEY (current_license_id, user_id) REFERENCES recycler_licenses (license_id, recycler_user_id) ON DELETE RESTRICT ON UPDATE RESTRICT'
);
PREPARE foundation_statement FROM @foundation_ddl;
EXECUTE foundation_statement;
DEALLOCATE PREPARE foundation_statement;
SET @foundation_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='recycler_license_scopes' AND CONSTRAINT_NAME='chk_scope_evidence'),
    'DO 0',
    'ALTER TABLE recycler_license_scopes ADD CONSTRAINT chk_scope_evidence CHECK (covers_high_risk IN (0,1) AND (covers_high_risk=0 OR authorization_basis<>''EPL'') AND document_sha256 COLLATE utf8mb4_bin REGEXP ''^[0-9a-f]{64}$'' AND CHAR_LENGTH(TRIM(waste_description))>0 AND CHAR_LENGTH(TRIM(evidence_reference))>0 AND CHAR_LENGTH(TRIM(licence_conditions))>0)'
);
PREPARE foundation_statement FROM @foundation_ddl;
EXECUTE foundation_statement;
DEALLOCATE PREPARE foundation_statement;


-- Adopt the compatible legacy phone-change table. Registration OTPs remain separate.
-- Preflight existing definitions and duplicate active targets. No history is deleted or backfilled.
CREATE TABLE IF NOT EXISTS `recycler_phone_change_challenges` (
  `challenge_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `recycler_user_id` bigint(20) unsigned NOT NULL,
  `original_mobile_number` varchar(20) NOT NULL,
  `proposed_mobile_number` varchar(20) NOT NULL,
  `otp_hash` varchar(255) NOT NULL,
  `session_context_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `password_state_fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `attempt_count` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `expires_at` datetime NOT NULL,
  `delivery_status` enum('PENDING','SENT','FAILED') NOT NULL DEFAULT 'PENDING',
  `sent_at` datetime DEFAULT NULL,
  `verified_at` datetime DEFAULT NULL,
  `invalidated_at` datetime DEFAULT NULL,
  `active_recycler_user_id` bigint(20) unsigned GENERATED ALWAYS AS (case when `verified_at` is null and `invalidated_at` is null then `recycler_user_id` else NULL end) STORED,
  PRIMARY KEY (`challenge_id`),
  UNIQUE KEY `uq_phone_change_one_active` (`active_recycler_user_id`),
  KEY `idx_phone_change_owner_created` (`recycler_user_id`,`created_at`),
  KEY `idx_phone_change_target_created` (`proposed_mobile_number`,`created_at`),
  CONSTRAINT `fk_phone_change_recycler_restrict` FOREIGN KEY (`recycler_user_id`) REFERENCES `authorized_recyclers` (`user_id`) ON UPDATE RESTRICT,
  CONSTRAINT `chk_phone_change_numbers` CHECK (`original_mobile_number` regexp '^947[0-9]{8}$' and `proposed_mobile_number` regexp '^947[0-9]{8}$' and `original_mobile_number` <> `proposed_mobile_number`),
  CONSTRAINT `chk_phone_change_bindings` CHECK (`session_context_hash` regexp '^[0-9a-f]{64}$' and `password_state_fingerprint` regexp '^[0-9a-f]{64}$'),
  CONSTRAINT `chk_phone_change_attempts` CHECK (`attempt_count` <= 5),
  CONSTRAINT `chk_phone_change_expiry` CHECK (`expires_at` > `created_at`),
  CONSTRAINT `chk_phone_change_delivery` CHECK (`delivery_status` = 'PENDING' and `sent_at` is null or `delivery_status` = 'SENT' and `sent_at` is not null and `sent_at` >= `created_at` or `delivery_status` = 'FAILED' and `sent_at` is null and `invalidated_at` is not null),
  CONSTRAINT `chk_phone_change_terminal_state` CHECK ((`verified_at` is null or `invalidated_at` is null and `delivery_status` = 'SENT' and `verified_at` >= `sent_at` and `verified_at` <= `expires_at` and `attempt_count` < 5) and (`invalidated_at` is null or `invalidated_at` >= `created_at`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_phone_change_challenges' AND COLUMN_NAME='active_proposed_mobile_number'), 'DO 0', 'ALTER TABLE recycler_phone_change_challenges ADD COLUMN active_proposed_mobile_number VARCHAR(20)
        GENERATED ALWAYS AS (CASE WHEN verified_at IS NULL AND invalidated_at IS NULL THEN proposed_mobile_number ELSE NULL END) STORED');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_phone_change_challenges' AND INDEX_NAME='uq_phone_change_active_target'), 'DO 0', 'ALTER TABLE recycler_phone_change_challenges ADD UNIQUE INDEX uq_phone_change_active_target (active_proposed_mobile_number)');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;


-- Additive licence renewal storage. No legacy request, document or scope backfill.
CREATE TABLE IF NOT EXISTS `recycler_license_update_requests` (
  `request_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `recycler_user_id` bigint(20) unsigned NOT NULL,
  `current_license_id` bigint(20) unsigned DEFAULT NULL,
  `requested_license_number` varchar(100) NOT NULL,
  `requested_expiry_date` date NOT NULL,
  `document_path` varchar(500) NOT NULL,
  `request_status` enum('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `reviewed_by_admin_user_id` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_note` varchar(500) DEFAULT NULL,
  `pending_recycler_user_id` bigint(20) unsigned GENERATED ALWAYS AS (case when `request_status` = 'PENDING' then `recycler_user_id` else NULL end) STORED,
  PRIMARY KEY (`request_id`),
  UNIQUE KEY `uq_recycler_license_one_pending` (`pending_recycler_user_id`),
  KEY `idx_license_update_owner` (`recycler_user_id`,`request_status`,`submitted_at`),
  KEY `idx_license_update_current` (`current_license_id`),
  KEY `idx_license_update_reviewer` (`reviewed_by_admin_user_id`),
  CONSTRAINT `fk_license_update_admin_restrict` FOREIGN KEY (`reviewed_by_admin_user_id`) REFERENCES `administrators` (`user_id`) ON UPDATE RESTRICT,
  CONSTRAINT `fk_license_update_current` FOREIGN KEY (`current_license_id`) REFERENCES `recycler_licenses` (`license_id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_license_update_recycler_guarded` FOREIGN KEY (`recycler_user_id`) REFERENCES `authorized_recyclers` (`user_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `chk_license_update_review` CHECK (`request_status` = 'PENDING' and `reviewed_by_admin_user_id` is null and `reviewed_at` is null and `review_note` is null or `request_status` = 'APPROVED' and `reviewed_by_admin_user_id` is not null and `reviewed_at` is not null or `request_status` = 'REJECTED' and `reviewed_by_admin_user_id` is not null and `reviewed_at` is not null and `review_note` is not null)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `recycler_license_revisions` (
  `revision_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `license_id` bigint(20) unsigned NOT NULL,
  `update_request_id` bigint(20) unsigned NOT NULL,
  `previous_license_number` varchar(100) NOT NULL,
  `previous_expiry_date` date NOT NULL,
  `previous_document_path` varchar(500) DEFAULT NULL,
  `previous_license_status` enum('PENDING','VALID','REJECTED','EXPIRED','REVOKED','SUPERSEDED') NOT NULL,
  `previous_submitted_at` datetime NOT NULL,
  `previous_reviewed_by_admin_user_id` bigint(20) unsigned DEFAULT NULL,
  `previous_reviewed_at` datetime DEFAULT NULL,
  `previous_review_note` varchar(500) DEFAULT NULL,
  `archived_at` datetime NOT NULL DEFAULT current_timestamp(),
  `archived_by_admin_user_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`revision_id`),
  UNIQUE KEY `uq_license_revision_request` (`update_request_id`),
  KEY `idx_license_revision_history` (`license_id`,`archived_at`),
  KEY `fk_license_revision_admin` (`archived_by_admin_user_id`),
  CONSTRAINT `fk_license_revision_admin` FOREIGN KEY (`archived_by_admin_user_id`) REFERENCES `administrators` (`user_id`) ON UPDATE CASCADE,
  CONSTRAINT `fk_license_revision_license` FOREIGN KEY (`license_id`) REFERENCES `recycler_licenses` (`license_id`) ON DELETE CASCADE ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_license_update_requests' AND COLUMN_NAME='document_sha256'), 'DO 0', 'ALTER TABLE recycler_license_update_requests ADD COLUMN document_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_license_update_requests' AND COLUMN_NAME='current_identity_sha256'), 'DO 0', 'ALTER TABLE recycler_license_update_requests ADD COLUMN current_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_license_update_requests' AND COLUMN_NAME='current_document_sha256'), 'DO 0', 'ALTER TABLE recycler_license_update_requests ADD COLUMN current_document_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_license_update_requests' AND COLUMN_NAME='explanation'), 'DO 0', 'ALTER TABLE recycler_license_update_requests ADD COLUMN explanation VARCHAR(500) NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_license_revisions' AND COLUMN_NAME='previous_document_sha256'), 'DO 0', 'ALTER TABLE recycler_license_revisions ADD COLUMN previous_document_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_license_revisions' AND COLUMN_NAME='previous_document_version'), 'DO 0', 'ALTER TABLE recycler_license_revisions ADD COLUMN previous_document_version BIGINT UNSIGNED NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;

-- Adopt the established request contract without changing existing decisions.
ALTER TABLE recycler_capabilities MODIFY COLUMN capability_status ENUM('PENDING','APPROVED','REJECTED','SUSPENDED','INACTIVE') NOT NULL DEFAULT 'PENDING';
CREATE TABLE IF NOT EXISTS `recycler_capability_change_requests` (
  `request_id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `recycler_user_id` bigint(20) unsigned NOT NULL,
  `category_id` bigint(20) unsigned NOT NULL,
  `request_type` enum('ADD','UPDATE','DEACTIVATE') NOT NULL,
  `previous_capability_status` enum('PENDING','APPROVED','REJECTED','SUSPENDED','INACTIVE') DEFAULT NULL,
  `previous_can_handle_high_risk` tinyint(1) DEFAULT NULL,
  `requested_can_handle_high_risk` tinyint(1) DEFAULT NULL,
  `request_reason` varchar(500) NOT NULL,
  `request_status` enum('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
  `reviewed_by_admin_user_id` bigint(20) unsigned DEFAULT NULL,
  `reviewed_at` datetime DEFAULT NULL,
  `review_note` varchar(500) DEFAULT NULL,
  `pending_recycler_user_id` bigint(20) unsigned GENERATED ALWAYS AS (case when `request_status` = 'PENDING' then `recycler_user_id` else NULL end) STORED,
  `pending_category_id` bigint(20) unsigned GENERATED ALWAYS AS (case when `request_status` = 'PENDING' then `category_id` else NULL end) STORED,
  PRIMARY KEY (`request_id`),
  UNIQUE KEY `uq_capability_one_pending` (`pending_recycler_user_id`,`pending_category_id`),
  KEY `idx_capability_request_owner` (`recycler_user_id`,`request_status`,`submitted_at`),
  KEY `idx_capability_request_category` (`category_id`),
  KEY `idx_capability_request_reviewer` (`reviewed_by_admin_user_id`),
  CONSTRAINT `fk_capability_request_admin_restrict` FOREIGN KEY (`reviewed_by_admin_user_id`) REFERENCES `administrators` (`user_id`) ON UPDATE RESTRICT,
  CONSTRAINT `fk_capability_request_category_restrict` FOREIGN KEY (`category_id`) REFERENCES `waste_categories` (`category_id`) ON UPDATE RESTRICT,
  CONSTRAINT `fk_capability_request_recycler_restrict` FOREIGN KEY (`recycler_user_id`) REFERENCES `authorized_recyclers` (`user_id`) ON UPDATE RESTRICT,
  CONSTRAINT `chk_capability_request_reason` CHECK (char_length(trim(`request_reason`)) > 0),
  CONSTRAINT `chk_capability_request_snapshot` CHECK (`request_type` = 'ADD' and `previous_capability_status` is null and `previous_can_handle_high_risk` is null or `request_type` = 'UPDATE' and `previous_capability_status` is not null and `previous_capability_status` in ('APPROVED','INACTIVE') and `previous_can_handle_high_risk` is not null and (`previous_capability_status` = 'INACTIVE' or `previous_can_handle_high_risk` <> `requested_can_handle_high_risk`) or `request_type` = 'DEACTIVATE' and `previous_capability_status` is not null and `previous_capability_status` = 'APPROVED' and `previous_can_handle_high_risk` is not null),
  CONSTRAINT `chk_capability_request_risk` CHECK ((`previous_can_handle_high_risk` is null or `previous_can_handle_high_risk` in (0,1)) and (`request_type` = 'DEACTIVATE' and `requested_can_handle_high_risk` is null or `request_type` in ('ADD','UPDATE') and `requested_can_handle_high_risk` is not null and `requested_can_handle_high_risk` in (0,1))),
  CONSTRAINT `chk_capability_request_review` CHECK (`request_status` = 'PENDING' and `reviewed_by_admin_user_id` is null and `reviewed_at` is null and `review_note` is null or `request_status` = 'APPROVED' and `reviewed_by_admin_user_id` is not null and `reviewed_at` is not null and `reviewed_at` >= `submitted_at` or `request_status` = 'REJECTED' and `reviewed_by_admin_user_id` is not null and `reviewed_at` is not null and `reviewed_at` >= `submitted_at` and `review_note` is not null and char_length(trim(`review_note`)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_capability_change_requests' AND COLUMN_NAME='capability_snapshot_json'), 'DO 0', 'ALTER TABLE recycler_capability_change_requests ADD COLUMN capability_snapshot_json LONGTEXT NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_capability_change_requests' AND COLUMN_NAME='license_identity_sha256'), 'DO 0', 'ALTER TABLE recycler_capability_change_requests ADD COLUMN license_identity_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
SET @profile_ddl = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='recycler_capability_change_requests' AND COLUMN_NAME='approved_activity_snapshot_json'), 'DO 0', 'ALTER TABLE recycler_capability_change_requests ADD COLUMN approved_activity_snapshot_json TEXT NULL');
PREPARE profile_statement FROM @profile_ddl;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;

-- Staff account request intake
CREATE TABLE IF NOT EXISTS `staff_account_requests` (
    `request_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `source_system` ENUM('GOOGLE_FORMS_CSV', 'NATIVE_WEB') NOT NULL DEFAULT 'GOOGLE_FORMS_CSV',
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

DELIMITER $$

DROP TRIGGER IF EXISTS `trg_administrators_role_bi`$$
CREATE TRIGGER `trg_administrators_role_bi`
BEFORE INSERT ON `administrators`
FOR EACH ROW
BEGIN
    IF (SELECT `role` FROM `users` WHERE `user_id` = NEW.`user_id`) <> 'ADMIN' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Administrator profile requires an ADMIN user';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_public_profiles_role_bi`$$
CREATE TRIGGER `trg_public_profiles_role_bi`
BEFORE INSERT ON `public_profiles`
FOR EACH ROW
BEGIN
    IF (SELECT `role` FROM `users` WHERE `user_id` = NEW.`user_id`) <> 'PUBLIC_USER' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Public profile requires a PUBLIC_USER account';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_municipal_officers_role_bi`$$
CREATE TRIGGER `trg_municipal_officers_role_bi`
BEFORE INSERT ON `municipal_officers`
FOR EACH ROW
BEGIN
    IF (SELECT `role` FROM `users` WHERE `user_id` = NEW.`user_id`) <> 'MUNICIPAL_OFFICER' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Officer profile requires a MUNICIPAL_OFFICER user';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_collectors_role_bi`$$
CREATE TRIGGER `trg_collectors_role_bi`
BEFORE INSERT ON `collectors`
FOR EACH ROW
BEGIN
    IF (SELECT `role` FROM `users` WHERE `user_id` = NEW.`user_id`) <> 'COLLECTOR' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Collector profile requires a COLLECTOR user';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_recyclers_role_bi`$$
CREATE TRIGGER `trg_recyclers_role_bi`
BEFORE INSERT ON `authorized_recyclers`
FOR EACH ROW
BEGIN
    IF (SELECT `role` FROM `users` WHERE `user_id` = NEW.`user_id`) <> 'RECYCLER' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recycler profile requires a RECYCLER user';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_users_auth_version_bu`$$
CREATE TRIGGER `trg_users_auth_version_bu`
BEFORE UPDATE ON `users`
FOR EACH ROW
BEGIN
    IF NEW.`account_status` <> OLD.`account_status`
       OR NEW.`role` <> OLD.`role`
       OR NEW.`must_change_password` <> OLD.`must_change_password`
       OR BINARY NEW.`password_hash` <> BINARY OLD.`password_hash`
       OR (OLD.`mobile_verified_at` IS NOT NULL AND NEW.`mobile_verified_at` IS NULL) THEN
        SET NEW.`auth_version` = OLD.`auth_version` + 1;
    ELSE
        SET NEW.`auth_version` = OLD.`auth_version`;
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_users_admin_creator_bi`$$
CREATE TRIGGER `trg_users_admin_creator_bi`
BEFORE INSERT ON `users`
FOR EACH ROW
BEGIN
    IF NEW.`created_by_admin_user_id` IS NOT NULL
       AND NOT EXISTS (
           SELECT 1 FROM `users` u
           WHERE u.`user_id` = NEW.`created_by_admin_user_id`
             AND u.`role` = 'ADMIN'
             AND u.`account_status` = 'ACTIVE'
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Internal accounts must be created by an active administrator';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_schedule_assignments_one_active_bi`$$
CREATE TRIGGER `trg_schedule_assignments_one_active_bi`
BEFORE INSERT ON `schedule_assignments`
FOR EACH ROW
BEGIN
    DECLARE v_collection_date DATE;

    SELECT `collection_date`
      INTO v_collection_date
      FROM `area_collection_schedules`
     WHERE `schedule_id` = NEW.`schedule_id`;

    IF NEW.`unassigned_at` IS NULL
       AND EXISTS (
           SELECT 1 FROM `schedule_assignments`
           WHERE `schedule_id` = NEW.`schedule_id`
             AND `unassigned_at` IS NULL
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A schedule can have only one active collector and vehicle assignment';
    END IF;

    IF NEW.`unassigned_at` IS NULL
       AND EXISTS (
           SELECT 1
             FROM `schedule_assignments` sa
             JOIN `area_collection_schedules` s
               ON s.`schedule_id` = sa.`schedule_id`
            WHERE sa.`collector_user_id` = NEW.`collector_user_id`
              AND sa.`unassigned_at` IS NULL
              AND s.`collection_date` = v_collection_date
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The collector already has an active assignment on this collection date';
    END IF;

    IF NEW.`vehicle_id` IS NOT NULL
       AND NEW.`unassigned_at` IS NULL
       AND EXISTS (
           SELECT 1
             FROM `schedule_assignments` sa
             JOIN `area_collection_schedules` s
               ON s.`schedule_id` = sa.`schedule_id`
            WHERE sa.`vehicle_id` = NEW.`vehicle_id`
              AND sa.`unassigned_at` IS NULL
              AND s.`collection_date` = v_collection_date
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The vehicle already has an active assignment on this collection date';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_schedule_assignments_one_active_bu`$$
CREATE TRIGGER `trg_schedule_assignments_one_active_bu`
BEFORE UPDATE ON `schedule_assignments`
FOR EACH ROW
BEGIN
    DECLARE v_collection_date DATE;

    SELECT `collection_date`
      INTO v_collection_date
      FROM `area_collection_schedules`
     WHERE `schedule_id` = NEW.`schedule_id`;

    IF NEW.`unassigned_at` IS NULL
       AND EXISTS (
           SELECT 1 FROM `schedule_assignments`
           WHERE `schedule_id` = NEW.`schedule_id`
             AND `unassigned_at` IS NULL
             AND `assignment_id` <> OLD.`assignment_id`
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A schedule can have only one active collector and vehicle assignment';
    END IF;

    IF NEW.`unassigned_at` IS NULL
       AND EXISTS (
           SELECT 1
             FROM `schedule_assignments` sa
             JOIN `area_collection_schedules` s
               ON s.`schedule_id` = sa.`schedule_id`
            WHERE sa.`collector_user_id` = NEW.`collector_user_id`
              AND sa.`unassigned_at` IS NULL
              AND sa.`assignment_id` <> OLD.`assignment_id`
              AND s.`collection_date` = v_collection_date
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The collector already has an active assignment on this collection date';
    END IF;

    IF NEW.`vehicle_id` IS NOT NULL
       AND NEW.`unassigned_at` IS NULL
       AND EXISTS (
           SELECT 1
             FROM `schedule_assignments` sa
             JOIN `area_collection_schedules` s
               ON s.`schedule_id` = sa.`schedule_id`
            WHERE sa.`vehicle_id` = NEW.`vehicle_id`
              AND sa.`unassigned_at` IS NULL
              AND sa.`assignment_id` <> OLD.`assignment_id`
              AND s.`collection_date` = v_collection_date
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The vehicle already has an active assignment on this collection date';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_requests_schedule_eligibility_bi`$$
CREATE TRIGGER `trg_requests_schedule_eligibility_bi`
BEFORE INSERT ON `e_waste_requests`
FOR EACH ROW
BEGIN
    DECLARE v_status VARCHAR(32);
    DECLARE v_cutoff DATETIME;
    DECLARE v_capacity INT;
    DECLARE v_schedule_area BIGINT UNSIGNED;
    DECLARE v_user_area BIGINT UNSIGNED;
    DECLARE v_request_count INT;

    SELECT `schedule_status`, `request_cutoff_at`, `request_capacity`, `postal_area_id`
      INTO v_status, v_cutoff, v_capacity, v_schedule_area
      FROM `area_collection_schedules`
     WHERE `schedule_id` = NEW.`schedule_id`;

    SELECT `postal_area_id`
      INTO v_user_area
      FROM `public_profiles`
     WHERE `user_id` = NEW.`public_user_id`;

    SELECT COUNT(*)
      INTO v_request_count
      FROM `e_waste_requests`
     WHERE `schedule_id` = NEW.`schedule_id`
       AND `request_status` NOT IN ('REJECTED', 'CANCELLED');

    IF v_status <> 'OPEN' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Pickup requests require an OPEN schedule';
    END IF;
    IF CURRENT_TIMESTAMP > v_cutoff THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The schedule request cutoff has passed';
    END IF;
    IF v_user_area <> v_schedule_area THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The public user and schedule must belong to the same postal area';
    END IF;
    IF v_request_count >= v_capacity THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The schedule request capacity has been reached';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_schedule_collections_assignment_bi`$$
CREATE TRIGGER `trg_schedule_collections_assignment_bi`
BEFORE INSERT ON `schedule_collections`
FOR EACH ROW
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM `schedule_assignments`
        WHERE `schedule_id` = NEW.`schedule_id`
          AND `collector_user_id` = NEW.`submitted_by_collector_user_id`
          AND `unassigned_at` IS NULL
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only the active assigned collector can submit the schedule collection';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_collection_records_schedule_bi`$$
CREATE TRIGGER `trg_collection_records_schedule_bi`
BEFORE INSERT ON `collection_records`
FOR EACH ROW
BEGIN
    DECLARE v_collection_schedule BIGINT UNSIGNED;
    DECLARE v_request_schedule BIGINT UNSIGNED;

    SELECT `schedule_id` INTO v_collection_schedule
      FROM `schedule_collections`
     WHERE `schedule_collection_id` = NEW.`schedule_collection_id`;

    SELECT `schedule_id` INTO v_request_schedule
      FROM `e_waste_requests`
     WHERE `request_id` = NEW.`request_id`;

    IF v_collection_schedule <> v_request_schedule THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The collection record request belongs to a different schedule';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_collection_record_items_request_bi`$$
CREATE TRIGGER `trg_collection_record_items_request_bi`
BEFORE INSERT ON `collection_record_items`
FOR EACH ROW
BEGIN
    DECLARE v_record_request BIGINT UNSIGNED;
    DECLARE v_item_request BIGINT UNSIGNED;

    SELECT `request_id` INTO v_record_request
      FROM `collection_records`
     WHERE `collection_record_id` = NEW.`collection_record_id`;

    SELECT `request_id` INTO v_item_request
      FROM `request_items`
     WHERE `request_item_id` = NEW.`request_item_id`;

    IF v_record_request <> v_item_request THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The collected item belongs to a different pickup request';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_e_lot_status_bi`$$
CREATE TRIGGER `trg_e_lot_status_bi`
BEFORE INSERT ON `e_lots`
FOR EACH ROW
BEGIN
    IF NEW.`lot_status` = 'REJECTED'
       AND (NEW.`verified_by_officer_user_id` IS NULL OR NEW.`verified_at` IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A rejected E-Lot requires officer verification details';
    END IF;

    IF NEW.`lot_status` IN ('OPEN_FOR_BIDDING', 'AWARDED', 'COMPLETED')
       AND (
           NEW.`verified_by_officer_user_id` IS NULL OR NEW.`verified_at` IS NULL
           OR NEW.`bidding_open_at` IS NULL OR NEW.`bidding_close_at` IS NULL
           OR NEW.`bidding_close_at` <= NEW.`bidding_open_at`
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An approved E-Lot requires verification and a valid bidding window';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_e_lot_status_bu`$$
CREATE TRIGGER `trg_e_lot_status_bu`
BEFORE UPDATE ON `e_lots`
FOR EACH ROW
BEGIN
    IF NEW.`lot_status` = 'REJECTED'
       AND (NEW.`verified_by_officer_user_id` IS NULL OR NEW.`verified_at` IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A rejected E-Lot requires officer verification details';
    END IF;

    IF NEW.`lot_status` IN ('OPEN_FOR_BIDDING', 'AWARDED', 'COMPLETED')
       AND (
           NEW.`verified_by_officer_user_id` IS NULL OR NEW.`verified_at` IS NULL
           OR NEW.`bidding_open_at` IS NULL OR NEW.`bidding_close_at` IS NULL
           OR NEW.`bidding_close_at` <= NEW.`bidding_open_at`
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An approved E-Lot requires verification and a valid bidding window';
    END IF;

    IF NEW.`lot_status` IN ('AWARDED', 'COMPLETED')
       AND NOT EXISTS (
           SELECT 1 FROM `recycler_bids`
           WHERE `e_lot_id` = NEW.`e_lot_id`
             AND `bid_status` = 'WINNING'
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An awarded E-Lot requires one winning bid';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_e_lot_items_verified_source_bi`$$
CREATE TRIGGER `trg_e_lot_items_verified_source_bi`
BEFORE INSERT ON `e_lot_items`
FOR EACH ROW
BEGIN
    DECLARE v_verification_status VARCHAR(20);
    DECLARE v_item_result VARCHAR(20);
    DECLARE v_source_category BIGINT UNSIGNED;
    DECLARE v_source_collector BIGINT UNSIGNED;
    DECLARE v_lot_category BIGINT UNSIGNED;
    DECLARE v_lot_collector BIGINT UNSIGNED;

    SELECT sc.`verification_status`, cri.`item_result`, wi.`category_id`, sc.`submitted_by_collector_user_id`
      INTO v_verification_status, v_item_result, v_source_category, v_source_collector
      FROM `collection_record_items` cri
      JOIN `collection_records` cr ON cr.`collection_record_id` = cri.`collection_record_id`
      JOIN `schedule_collections` sc ON sc.`schedule_collection_id` = cr.`schedule_collection_id`
      JOIN `request_items` ri ON ri.`request_item_id` = cri.`request_item_id`
      JOIN `e_waste_items` wi ON wi.`waste_item_id` = ri.`waste_item_id`
     WHERE cri.`record_item_id` = NEW.`record_item_id`;

    SELECT `category_id`, `created_by_collector_user_id`
      INTO v_lot_category, v_lot_collector
      FROM `e_lots`
     WHERE `e_lot_id` = NEW.`e_lot_id`;

    IF v_verification_status <> 'VERIFIED' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only officer-verified collection items can enter an E-Lot';
    END IF;
    IF v_item_result NOT IN ('COLLECTED', 'PARTIAL') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A not-collected item cannot enter an E-Lot';
    END IF;
    IF v_source_category <> v_lot_category THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'All E-Lot items must match the E-Lot category';
    END IF;
    IF v_source_collector <> v_lot_collector THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A collector can lot only items from their own verified schedules';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_recycler_bids_eligibility_bi`$$
CREATE TRIGGER `trg_recycler_bids_eligibility_bi`
BEFORE INSERT ON `recycler_bids`
FOR EACH ROW
BEGIN
    DECLARE v_lot_status VARCHAR(30);
    DECLARE v_open_at DATETIME;
    DECLARE v_close_at DATETIME;
    DECLARE v_category_id BIGINT UNSIGNED;
    DECLARE v_recycler_status VARCHAR(20);
    DECLARE v_license_count INT;
    DECLARE v_capability_count INT;
    DECLARE v_can_high_risk BOOLEAN;
    DECLARE v_has_high_risk BOOLEAN;

    IF NEW.`bid_status` <> 'SUBMITTED' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A new recycler bid must start with SUBMITTED status';
    END IF;

    SELECT `lot_status`, `bidding_open_at`, `bidding_close_at`, `category_id`
      INTO v_lot_status, v_open_at, v_close_at, v_category_id
      FROM `e_lots`
     WHERE `e_lot_id` = NEW.`e_lot_id`;

    SELECT `verification_status` INTO v_recycler_status
      FROM `authorized_recyclers`
     WHERE `user_id` = NEW.`recycler_user_id`;

    SELECT COUNT(*) INTO v_license_count
      FROM `recycler_licenses`
     WHERE `recycler_user_id` = NEW.`recycler_user_id`
       AND `license_status` = 'VALID'
       AND `expiry_date` >= CURRENT_DATE;

    SELECT COUNT(*), COALESCE(MAX(`can_handle_high_risk`), FALSE)
      INTO v_capability_count, v_can_high_risk
      FROM `recycler_capabilities`
     WHERE `recycler_user_id` = NEW.`recycler_user_id`
       AND `category_id` = v_category_id
       AND `capability_status` = 'APPROVED';

    SELECT EXISTS (
        SELECT 1
          FROM `e_lot_items` eli
          JOIN `collection_record_items` cri ON cri.`record_item_id` = eli.`record_item_id`
         WHERE eli.`e_lot_id` = NEW.`e_lot_id`
           AND cri.`actual_risk_level` = 'HIGH'
    ) INTO v_has_high_risk;

    IF v_lot_status <> 'OPEN_FOR_BIDDING'
       OR CURRENT_TIMESTAMP < v_open_at
       OR CURRENT_TIMESTAMP > v_close_at THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The E-Lot is not currently open for bidding';
    END IF;
    IF v_recycler_status <> 'VERIFIED' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only verified recyclers can bid';
    END IF;
    IF v_license_count = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A valid recycler licence is required to bid';
    END IF;
    IF v_capability_count = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recycler capability does not match the E-Lot category';
    END IF;
    IF v_has_high_risk AND NOT v_can_high_risk THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'High-risk handling capability is required for this E-Lot';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_recycler_bids_one_winner_bi`$$
CREATE TRIGGER `trg_recycler_bids_one_winner_bi`
BEFORE INSERT ON `recycler_bids`
FOR EACH ROW
BEGIN
    IF NEW.`bid_status` = 'WINNING'
       AND EXISTS (
           SELECT 1 FROM `recycler_bids`
           WHERE `e_lot_id` = NEW.`e_lot_id`
             AND `bid_status` = 'WINNING'
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An E-Lot can have only one winning bid';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_recycler_bids_rules_bu`$$
DROP TRIGGER IF EXISTS `trg_recycler_bids_one_winner_bu`$$
CREATE TRIGGER `trg_recycler_bids_rules_bu`
BEFORE UPDATE ON `recycler_bids`
FOR EACH ROW
BEGIN
    DECLARE v_lot_status VARCHAR(30);
    DECLARE v_open_at DATETIME;
    DECLARE v_close_at DATETIME;
    DECLARE v_category_id BIGINT UNSIGNED;
    DECLARE v_recycler_status VARCHAR(20);
    DECLARE v_license_count INT;
    DECLARE v_capability_count INT;
    DECLARE v_can_high_risk BOOLEAN;
    DECLARE v_has_high_risk BOOLEAN;

    IF NEW.`e_lot_id` <> OLD.`e_lot_id`
       OR NEW.`recycler_user_id` <> OLD.`recycler_user_id` THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A bid cannot be moved to another E-Lot or recycler';
    END IF;

    IF NEW.`bid_amount` <> OLD.`bid_amount` THEN
        IF OLD.`bid_status` <> 'SUBMITTED' OR NEW.`bid_status` <> 'SUBMITTED' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only a submitted bid can be updated';
        END IF;

        SELECT `lot_status`, `bidding_open_at`, `bidding_close_at`, `category_id`
          INTO v_lot_status, v_open_at, v_close_at, v_category_id
          FROM `e_lots`
         WHERE `e_lot_id` = NEW.`e_lot_id`;

        SELECT `verification_status`
          INTO v_recycler_status
          FROM `authorized_recyclers`
         WHERE `user_id` = NEW.`recycler_user_id`;

        SELECT COUNT(*)
          INTO v_license_count
          FROM `recycler_licenses`
         WHERE `recycler_user_id` = NEW.`recycler_user_id`
           AND `license_status` = 'VALID'
           AND `expiry_date` >= CURRENT_DATE;

        SELECT COUNT(*), COALESCE(MAX(`can_handle_high_risk`), FALSE)
          INTO v_capability_count, v_can_high_risk
          FROM `recycler_capabilities`
         WHERE `recycler_user_id` = NEW.`recycler_user_id`
           AND `category_id` = v_category_id
           AND `capability_status` = 'APPROVED';

        SELECT EXISTS (
            SELECT 1
              FROM `e_lot_items` eli
              JOIN `collection_record_items` cri
                ON cri.`record_item_id` = eli.`record_item_id`
             WHERE eli.`e_lot_id` = NEW.`e_lot_id`
               AND cri.`actual_risk_level` = 'HIGH'
        ) INTO v_has_high_risk;

        IF v_lot_status <> 'OPEN_FOR_BIDDING'
           OR CURRENT_TIMESTAMP < v_open_at
           OR CURRENT_TIMESTAMP > v_close_at THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'The E-Lot is not currently open for bid updates';
        END IF;
        IF v_recycler_status <> 'VERIFIED' THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Only verified recyclers can update bids';
        END IF;
        IF v_license_count = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A valid recycler licence is required to update a bid';
        END IF;
        IF v_capability_count = 0 THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Recycler capability does not match the E-Lot category';
        END IF;
        IF v_has_high_risk AND NOT v_can_high_risk THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'High-risk handling capability is required for this E-Lot';
        END IF;
    END IF;

    IF NEW.`bid_status` IN ('WINNING', 'REJECTED')
       AND (NEW.`reviewed_by_officer_user_id` IS NULL OR NEW.`reviewed_at` IS NULL) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Reviewed bid statuses require officer review details';
    END IF;

    IF NEW.`bid_status` = 'WINNING'
       AND EXISTS (
           SELECT 1 FROM `recycler_bids`
           WHERE `e_lot_id` = NEW.`e_lot_id`
             AND `bid_status` = 'WINNING'
             AND `bid_id` <> OLD.`bid_id`
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'An E-Lot can have only one winning bid';
    END IF;
END$$

-- Keep this trigger pair in sync with 20261201_recycler_bid_scope_compatibility.sql.
DROP TRIGGER IF EXISTS trg_recycler_bid_coverage_bi$$
CREATE TRIGGER trg_recycler_bid_coverage_bi BEFORE INSERT ON recycler_bids
FOR EACH ROW FOLLOWS trg_recycler_bids_one_winner_bi
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM e_lots l
    JOIN authorized_recyclers r ON r.user_id = NEW.recycler_user_id
    JOIN recycler_licenses lic
      ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
    JOIN recycler_license_scopes s ON s.license_id = lic.license_id AND s.category_id = l.category_id
    JOIN waste_categories c ON c.category_id = l.category_id AND c.category_status = 'ACTIVE'
    JOIN recycler_authorized_activities a
      ON a.recycler_user_id = r.user_id AND a.activity_type = s.activity_type AND a.activity_status = 'APPROVED'
    WHERE l.e_lot_id = NEW.e_lot_id AND ((EXISTS (SELECT 1 FROM e_lot_items source WHERE source.e_lot_id = l.e_lot_id)
            AND NOT EXISTS (
                SELECT 1 FROM e_lot_items source
                LEFT JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
                LEFT JOIN request_items ri ON ri.request_item_id = ci.request_item_id
                LEFT JOIN e_waste_items wi ON wi.waste_item_id = ri.waste_item_id
                LEFT JOIN collection_records cr ON cr.collection_record_id = ci.collection_record_id
                LEFT JOIN e_waste_requests req ON req.request_id = cr.request_id
                LEFT JOIN schedule_collections sc ON sc.schedule_collection_id = cr.schedule_collection_id
                WHERE source.e_lot_id = l.e_lot_id AND (
                    ci.record_item_id IS NULL OR ri.request_item_id IS NULL OR wi.waste_item_id IS NULL
                    OR cr.collection_record_id IS NULL OR req.request_id IS NULL OR sc.schedule_collection_id IS NULL
                    OR ci.actual_risk_level IS NULL OR ci.actual_risk_level NOT IN ('LOW','MEDIUM','HIGH')
                    OR ri.applied_risk_level IS NULL OR ri.applied_risk_level NOT IN ('LOW','MEDIUM','HIGH')
                    OR wi.category_id <> l.category_id OR ri.request_id <> cr.request_id
                    OR req.schedule_id <> sc.schedule_id OR sc.verification_status <> 'VERIFIED'
                    OR sc.submitted_by_collector_user_id <> l.created_by_collector_user_id
                    OR ci.actual_quantity < 1 OR ci.actual_quantity > ri.quantity
                    OR ci.actual_weight_kg IS NULL OR ci.actual_weight_kg <= 0 OR ci.actual_condition IS NULL
                    OR ci.item_result <> IF(ci.actual_quantity = ri.quantity, 'COLLECTED', 'PARTIAL')
                )
            )) AND EXISTS (
            SELECT 1 FROM users u
            JOIN authorized_recyclers r ON r.user_id = u.user_id
            JOIN recycler_licenses lic ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
            JOIN recycler_capabilities cap ON cap.recycler_user_id = r.user_id AND cap.category_id = l.category_id
            WHERE u.user_id = NEW.recycler_user_id
              AND u.role = 'RECYCLER' AND u.account_status = 'ACTIVE'
              AND r.verification_status = 'VERIFIED'
              AND lic.license_status = 'VALID' AND lic.expiry_date >= CURRENT_DATE
              AND lic.reviewed_by_admin_user_id IS NOT NULL AND lic.reviewed_at IS NOT NULL
              AND cap.capability_status = 'APPROVED'
              AND (cap.can_handle_high_risk = 1 OR NOT (EXISTS (
            SELECT 1 FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            WHERE source.e_lot_id = l.e_lot_id
              AND (ri.applied_risk_level = 'HIGH' OR ci.actual_risk_level = 'HIGH')
        )))
        ))
      AND s.scope_status = 'VERIFIED'
      AND BINARY s.license_number = BINARY lic.license_number
      AND s.expiry_date = lic.expiry_date
      AND BINARY s.document_path = BINARY lic.document_path
      AND (s.covers_high_risk = 1 OR NOT (EXISTS (
            SELECT 1 FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            WHERE source.e_lot_id = l.e_lot_id
              AND (ri.applied_risk_level = 'HIGH' OR ci.actual_risk_level = 'HIGH')
        )))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Current verified licence scope is required for bidding';
  END IF;
END$$

DROP TRIGGER IF EXISTS trg_recycler_bid_coverage_bu$$
CREATE TRIGGER trg_recycler_bid_coverage_bu BEFORE UPDATE ON recycler_bids
FOR EACH ROW FOLLOWS trg_recycler_bids_rules_bu
BEGIN
  IF NEW.bid_amount <> OLD.bid_amount AND NOT EXISTS (
    SELECT 1 FROM e_lots l
    JOIN authorized_recyclers r ON r.user_id = NEW.recycler_user_id
    JOIN recycler_licenses lic
      ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
    JOIN recycler_license_scopes s ON s.license_id = lic.license_id AND s.category_id = l.category_id
    JOIN waste_categories c ON c.category_id = l.category_id AND c.category_status = 'ACTIVE'
    JOIN recycler_authorized_activities a
      ON a.recycler_user_id = r.user_id AND a.activity_type = s.activity_type AND a.activity_status = 'APPROVED'
    WHERE l.e_lot_id = NEW.e_lot_id AND ((EXISTS (SELECT 1 FROM e_lot_items source WHERE source.e_lot_id = l.e_lot_id)
            AND NOT EXISTS (
                SELECT 1 FROM e_lot_items source
                LEFT JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
                LEFT JOIN request_items ri ON ri.request_item_id = ci.request_item_id
                LEFT JOIN e_waste_items wi ON wi.waste_item_id = ri.waste_item_id
                LEFT JOIN collection_records cr ON cr.collection_record_id = ci.collection_record_id
                LEFT JOIN e_waste_requests req ON req.request_id = cr.request_id
                LEFT JOIN schedule_collections sc ON sc.schedule_collection_id = cr.schedule_collection_id
                WHERE source.e_lot_id = l.e_lot_id AND (
                    ci.record_item_id IS NULL OR ri.request_item_id IS NULL OR wi.waste_item_id IS NULL
                    OR cr.collection_record_id IS NULL OR req.request_id IS NULL OR sc.schedule_collection_id IS NULL
                    OR ci.actual_risk_level IS NULL OR ci.actual_risk_level NOT IN ('LOW','MEDIUM','HIGH')
                    OR ri.applied_risk_level IS NULL OR ri.applied_risk_level NOT IN ('LOW','MEDIUM','HIGH')
                    OR wi.category_id <> l.category_id OR ri.request_id <> cr.request_id
                    OR req.schedule_id <> sc.schedule_id OR sc.verification_status <> 'VERIFIED'
                    OR sc.submitted_by_collector_user_id <> l.created_by_collector_user_id
                    OR ci.actual_quantity < 1 OR ci.actual_quantity > ri.quantity
                    OR ci.actual_weight_kg IS NULL OR ci.actual_weight_kg <= 0 OR ci.actual_condition IS NULL
                    OR ci.item_result <> IF(ci.actual_quantity = ri.quantity, 'COLLECTED', 'PARTIAL')
                )
            )) AND EXISTS (
            SELECT 1 FROM users u
            JOIN authorized_recyclers r ON r.user_id = u.user_id
            JOIN recycler_licenses lic ON lic.license_id = r.current_license_id AND lic.recycler_user_id = r.user_id
            JOIN recycler_capabilities cap ON cap.recycler_user_id = r.user_id AND cap.category_id = l.category_id
            WHERE u.user_id = NEW.recycler_user_id
              AND u.role = 'RECYCLER' AND u.account_status = 'ACTIVE'
              AND r.verification_status = 'VERIFIED'
              AND lic.license_status = 'VALID' AND lic.expiry_date >= CURRENT_DATE
              AND lic.reviewed_by_admin_user_id IS NOT NULL AND lic.reviewed_at IS NOT NULL
              AND cap.capability_status = 'APPROVED'
              AND (cap.can_handle_high_risk = 1 OR NOT (EXISTS (
            SELECT 1 FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            WHERE source.e_lot_id = l.e_lot_id
              AND (ri.applied_risk_level = 'HIGH' OR ci.actual_risk_level = 'HIGH')
        )))
        ))
      AND s.scope_status = 'VERIFIED'
      AND BINARY s.license_number = BINARY lic.license_number
      AND s.expiry_date = lic.expiry_date
      AND BINARY s.document_path = BINARY lic.document_path
      AND (s.covers_high_risk = 1 OR NOT (EXISTS (
            SELECT 1 FROM e_lot_items source
            JOIN collection_record_items ci ON ci.record_item_id = source.record_item_id
            JOIN request_items ri ON ri.request_item_id = ci.request_item_id
            WHERE source.e_lot_id = l.e_lot_id
              AND (ri.applied_risk_level = 'HIGH' OR ci.actual_risk_level = 'HIGH')
        )))
  ) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Current verified licence scope is required for bidding';
  END IF;
END$$

DROP TRIGGER IF EXISTS `trg_handover_winning_bid_bi`$$
CREATE TRIGGER `trg_handover_winning_bid_bi`
BEFORE INSERT ON `handover_records`
FOR EACH ROW
BEGIN
    IF NOT EXISTS (
        SELECT 1
          FROM `recycler_bids` rb
          JOIN `e_lots` el ON el.`e_lot_id` = rb.`e_lot_id`
         WHERE rb.`bid_id` = NEW.`winning_bid_id`
           AND rb.`bid_status` = 'WINNING'
           AND el.`lot_status` = 'AWARDED'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A handover requires a winning bid from an AWARDED E-Lot';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_handover_winning_bid_bu`$$
CREATE TRIGGER `trg_handover_winning_bid_bu`
BEFORE UPDATE ON `handover_records`
FOR EACH ROW
BEGIN
    IF NEW.`winning_bid_id` <> OLD.`winning_bid_id` THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A handover cannot be moved to another winning bid';
    END IF;

    IF NOT EXISTS (
        SELECT 1
          FROM `recycler_bids` rb
          JOIN `e_lots` el ON el.`e_lot_id` = rb.`e_lot_id`
         WHERE rb.`bid_id` = NEW.`winning_bid_id`
           AND rb.`bid_status` = 'WINNING'
           AND el.`lot_status` IN ('AWARDED', 'COMPLETED')
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'A handover requires a valid winning bid';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_handover_complete_e_lot_ai`$$
CREATE TRIGGER `trg_handover_complete_e_lot_ai`
AFTER INSERT ON `handover_records`
FOR EACH ROW
BEGIN
    IF NEW.`handover_status` = 'COMPLETED' THEN
        UPDATE `e_lots` el
        JOIN `recycler_bids` rb ON rb.`e_lot_id` = el.`e_lot_id`
           SET el.`lot_status` = 'COMPLETED'
         WHERE rb.`bid_id` = NEW.`winning_bid_id`
           AND rb.`bid_status` = 'WINNING';
    END IF;
END$$

DROP TRIGGER IF EXISTS `trg_handover_complete_e_lot_au`$$
CREATE TRIGGER `trg_handover_complete_e_lot_au`
AFTER UPDATE ON `handover_records`
FOR EACH ROW
BEGIN
    IF NEW.`handover_status` = 'COMPLETED'
       AND OLD.`handover_status` <> 'COMPLETED' THEN
        UPDATE `e_lots` el
        JOIN `recycler_bids` rb ON rb.`e_lot_id` = el.`e_lot_id`
           SET el.`lot_status` = 'COMPLETED'
         WHERE rb.`bid_id` = NEW.`winning_bid_id`
           AND rb.`bid_status` = 'WINNING';
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_recycler_renewal_submission_bu$$
CREATE TRIGGER trg_recycler_renewal_submission_bu
BEFORE UPDATE ON recycler_license_update_requests FOR EACH ROW
BEGIN
    IF OLD.request_status <> 'PENDING' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A recorded licence renewal decision is immutable';
    END IF;
    IF OLD.document_sha256 IS NOT NULL AND (
        NOT (NEW.request_id <=> OLD.request_id) OR NOT (NEW.recycler_user_id <=> OLD.recycler_user_id)
        OR NOT (BINARY NEW.requested_license_number <=> BINARY OLD.requested_license_number)
        OR NOT (NEW.requested_expiry_date <=> OLD.requested_expiry_date)
        OR NOT (BINARY NEW.document_path <=> BINARY OLD.document_path)
        OR NOT (NEW.document_sha256 <=> OLD.document_sha256)
        OR NOT (NEW.current_identity_sha256 <=> OLD.current_identity_sha256)
        OR NOT (NEW.current_document_sha256 <=> OLD.current_document_sha256)
        OR NOT (NEW.submitted_at <=> OLD.submitted_at)
        OR NOT (BINARY NEW.explanation <=> BINARY OLD.explanation)
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A submitted licence renewal identity is immutable';
    END IF;
END$$

DROP TRIGGER IF EXISTS trg_recycler_capability_request_bu$$
CREATE TRIGGER trg_recycler_capability_request_bu
BEFORE UPDATE ON recycler_capability_change_requests FOR EACH ROW
BEGIN
 IF OLD.request_status <> 'PENDING' THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='A completed capability decision is immutable';
 END IF;
 IF OLD.capability_snapshot_json IS NOT NULL AND (
  NOT (NEW.recycler_user_id <=> OLD.recycler_user_id) OR NOT (NEW.category_id <=> OLD.category_id)
  OR NOT (NEW.request_id <=> OLD.request_id) OR NOT (NEW.request_type <=> OLD.request_type)
  OR NOT (NEW.previous_capability_status <=> OLD.previous_capability_status)
  OR NOT (NEW.previous_can_handle_high_risk <=> OLD.previous_can_handle_high_risk)
  OR NOT (NEW.requested_can_handle_high_risk <=> OLD.requested_can_handle_high_risk)
  OR NOT (BINARY NEW.request_reason <=> BINARY OLD.request_reason)
  OR NOT (BINARY NEW.capability_snapshot_json <=> BINARY OLD.capability_snapshot_json)
  OR NOT (NEW.license_identity_sha256 <=> OLD.license_identity_sha256)
  OR NOT (BINARY NEW.approved_activity_snapshot_json <=> BINARY OLD.approved_activity_snapshot_json)
  OR NOT (NEW.submitted_at <=> OLD.submitted_at)
 ) THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Submitted capability request metadata is immutable';
 END IF;
END$$

DELIMITER ;
