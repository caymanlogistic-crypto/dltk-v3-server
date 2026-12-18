-- Run in the selected 1C cache database. No document/mirror tables are touched.

-- The UTF-8 bytes represent the JSON path $."ИНН".
SET @ezz_party_column_ddl=IF(
    EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='onec_data_records' AND COLUMN_NAME='ezz_party_inn'
    ),
    'DO 0',
    'ALTER TABLE onec_data_records
        ADD COLUMN ezz_party_inn VARCHAR(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin
            GENERATED ALWAYS AS (CASE WHEN resource IN (''counterparties'',''organizations'') THEN
                LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,_utf8mb4 0x242E22D098D09DD09D22)),12) END) VIRTUAL,
        ALGORITHM=INSTANT'
);
PREPARE ezz_party_column_migration FROM @ezz_party_column_ddl;
EXECUTE ezz_party_column_migration;
DEALLOCATE PREPARE ezz_party_column_migration;

SET @ezz_party_index_ddl=IF(
    EXISTS(
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='onec_data_records' AND INDEX_NAME='onec_ezz_party_inn'
    ),
    'DO 0',
    'ALTER TABLE onec_data_records
        ADD INDEX onec_ezz_party_inn (resource,source_present,ezz_party_inn),
        ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE ezz_party_index_migration FROM @ezz_party_index_ddl;
EXECUTE ezz_party_index_migration;
DEALLOCATE PREPARE ezz_party_index_migration;

SET @ezz_contract_column_ddl=IF(
    EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='onec_data_records' AND COLUMN_NAME='ezz_contract_owner'
    ),
    'DO 0',
    'ALTER TABLE onec_data_records
        ADD COLUMN ezz_contract_owner VARCHAR(36) CHARACTER SET utf8mb4
            GENERATED ALWAYS AS (CASE WHEN resource=''contracts'' THEN
                LEFT(JSON_UNQUOTE(JSON_EXTRACT(payload,''$.Owner_Key'')),36) END) VIRTUAL,
        ALGORITHM=INSTANT'
);
PREPARE ezz_contract_column_migration FROM @ezz_contract_column_ddl;
EXECUTE ezz_contract_column_migration;
DEALLOCATE PREPARE ezz_contract_column_migration;

SET @ezz_contract_index_ddl=IF(
    EXISTS(
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='onec_data_records' AND INDEX_NAME='onec_ezz_contract_owner'
    ),
    'DO 0',
    'ALTER TABLE onec_data_records
        ADD INDEX onec_ezz_contract_owner (resource,source_present,ezz_contract_owner,ref_key),
        ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE ezz_contract_index_migration FROM @ezz_contract_index_ddl;
EXECUTE ezz_contract_index_migration;
DEALLOCATE PREPARE ezz_contract_index_migration;
