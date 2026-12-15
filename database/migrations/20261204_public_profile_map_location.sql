SET @profile_add_latitude = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'public_profiles'
          AND COLUMN_NAME = 'latitude'),
    'DO 0',
    'ALTER TABLE public_profiles ADD COLUMN latitude DECIMAL(10,7) NULL AFTER address'
);
PREPARE profile_statement FROM @profile_add_latitude;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;

SET @profile_add_longitude = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'public_profiles'
          AND COLUMN_NAME = 'longitude'),
    'DO 0',
    'ALTER TABLE public_profiles ADD COLUMN longitude DECIMAL(10,7) NULL AFTER latitude'
);
PREPARE profile_statement FROM @profile_add_longitude;
EXECUTE profile_statement;
DEALLOCATE PREPARE profile_statement;
