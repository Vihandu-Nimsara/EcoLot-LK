-- Apply after 20261122_staff_account_requests.sql. The existing source remains the CSV default.
-- Reapplying this migration preserves both source values and the response-key index.
ALTER TABLE `staff_account_requests`
    MODIFY COLUMN `source_system` ENUM('GOOGLE_FORMS_CSV', 'NATIVE_WEB') NOT NULL DEFAULT 'GOOGLE_FORMS_CSV';
