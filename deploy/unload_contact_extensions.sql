SET @unload_contact_extensions_lock_timeout = @@SESSION.lock_wait_timeout;
SET SESSION lock_wait_timeout = 5;

SET @unload_contact_extensions_ddl = IF(
    EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='unload_point_contacts' AND COLUMN_NAME='phone_extension'
    ),
    'DO 0',
    'ALTER TABLE unload_point_contacts ADD COLUMN phone_extension VARCHAR(12) CHARACTER SET ascii DEFAULT NULL AFTER phone'
);
PREPARE unload_contact_extensions_statement FROM @unload_contact_extensions_ddl;
EXECUTE unload_contact_extensions_statement;
DEALLOCATE PREPARE unload_contact_extensions_statement;
SET SESSION lock_wait_timeout = @unload_contact_extensions_lock_timeout;
