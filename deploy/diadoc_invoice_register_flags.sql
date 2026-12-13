SET @diadoc_register_flags_ddl=IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='diadoc_invoice_recognition' AND COLUMN_NAME='register_flags'),
    'DO 0',
    'ALTER TABLE diadoc_invoice_recognition ADD COLUMN register_flags TINYINT UNSIGNED NOT NULL DEFAULT 0'
);
PREPARE diadoc_register_flags_stmt FROM @diadoc_register_flags_ddl;
EXECUTE diadoc_register_flags_stmt;
DEALLOCATE PREPARE diadoc_register_flags_stmt;
