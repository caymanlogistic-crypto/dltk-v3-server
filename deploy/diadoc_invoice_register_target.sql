SET @diadoc_register_target_ddl=IF(
    EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='diadoc_invoice_registers' AND COLUMN_NAME='target_entity_id'),
    'DO 0',
    'ALTER TABLE diadoc_invoice_registers ADD COLUMN target_entity_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL'
);
PREPARE diadoc_register_target_stmt FROM @diadoc_register_target_ddl;
EXECUTE diadoc_register_target_stmt;
DEALLOCATE PREPARE diadoc_register_target_stmt;
