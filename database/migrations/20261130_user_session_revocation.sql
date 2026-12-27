-- Install before deploying the session validation code. Existing sessions must sign in again.
SET NAMES utf8mb4;
SET @auth_ddl = IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
        AND TABLE_NAME = 'users' AND COLUMN_NAME = 'auth_version'),
    'DO 0',
    'ALTER TABLE users ADD COLUMN auth_version BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER must_change_password'
);
PREPARE auth_stmt FROM @auth_ddl;
EXECUTE auth_stmt;
DEALLOCATE PREPARE auth_stmt;

DELIMITER $$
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
DELIMITER ;
