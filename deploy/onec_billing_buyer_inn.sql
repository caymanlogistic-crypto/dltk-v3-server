SET @onec_billing_buyer_column_ddl=IF(
    EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='onec_data_records' AND COLUMN_NAME='counterparty_inn'
    ),
    'DO 0',
    'ALTER TABLE onec_data_records
        ADD COLUMN counterparty_inn VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin
            GENERATED ALWAYS AS (CASE WHEN resource=''counterparties'' THEN
                LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,''$."ИНН"'')),32) END) VIRTUAL,
        ALGORITHM=INSTANT'
);
PREPARE onec_billing_buyer_column_migration FROM @onec_billing_buyer_column_ddl;
EXECUTE onec_billing_buyer_column_migration;
DEALLOCATE PREPARE onec_billing_buyer_column_migration;

SET @onec_billing_buyer_index_ddl=IF(
    EXISTS(
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='onec_data_records' AND INDEX_NAME='onec_billing_buyer_inn'
    ),
    'DO 0',
    'ALTER TABLE onec_data_records
        ADD INDEX onec_billing_buyer_inn (resource,source_present,counterparty_inn),
        ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE onec_billing_buyer_index_migration FROM @onec_billing_buyer_index_ddl;
EXECUTE onec_billing_buyer_index_migration;
DEALLOCATE PREPARE onec_billing_buyer_index_migration;
