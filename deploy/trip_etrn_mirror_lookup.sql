SET NAMES utf8mb4;

-- Keep the same first-token expressions that the legacy lookup uses.
SET @etrn_mirror_columns=IF(
    EXISTS(
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kontur_logistics_transportations' AND COLUMN_NAME='etrn_lookup_uid'
    ),
    'DO 0',
    'ALTER TABLE kontur_logistics_transportations
        ADD COLUMN etrn_lookup_number VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS
            (CASE WHEN CHAR_LENGTH(RTRIM(summary->>''$.waybillDocument.number''))<=191
                THEN RTRIM(summary->>''$.waybillDocument.number'') END) VIRTUAL,
        ADD COLUMN etrn_lookup_waybill_container VARCHAR(11) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS
            (REGEXP_REPLACE(REGEXP_SUBSTR(UPPER(summary->>''$.waybillDocument.number''),
                ''(?<![A-Z0-9])[A-Z]{4}[[:blank:]]*[0-9]{7}(?![A-Z0-9])''),''[[:blank:]]+'','''')) VIRTUAL,
        ADD COLUMN etrn_lookup_order_container VARCHAR(11) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS
            (REGEXP_REPLACE(REGEXP_SUBSTR(UPPER(detail->>''$.transportationInfo.orderDocument.number''),
                ''(?<![A-Z0-9])[A-Z]{4}[[:blank:]]*[0-9]{7}(?![A-Z0-9])''),''[[:blank:]]+'','''')) VIRTUAL,
        ADD COLUMN etrn_lookup_uid VARCHAR(36) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin GENERATED ALWAYS AS
            (CASE WHEN CHAR_LENGTH(RTRIM(detail->>''$.transportationInfo.mintransStatus.id''))=36
                THEN LOWER(RTRIM(detail->>''$.transportationInfo.mintransStatus.id'')) END) VIRTUAL,
        ALGORITHM=INSTANT'
);
PREPARE etrn_mirror_migration FROM @etrn_mirror_columns;
EXECUTE etrn_mirror_migration;
DEALLOCATE PREPARE etrn_mirror_migration;

SET @etrn_mirror_indexes=IF(
    EXISTS(
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='kontur_logistics_transportations' AND INDEX_NAME='kontur_etrn_lookup_uid'
    ),
    'DO 0',
    'ALTER TABLE kontur_logistics_transportations
        ADD INDEX kontur_etrn_lookup_number (box_id,etrn_lookup_number),
        ADD INDEX kontur_etrn_lookup_waybill (box_id,etrn_lookup_waybill_container),
        ADD INDEX kontur_etrn_lookup_order (box_id,etrn_lookup_order_container),
        ADD INDEX kontur_etrn_lookup_uid (box_id,etrn_lookup_uid),
        ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE etrn_mirror_migration FROM @etrn_mirror_indexes;
EXECUTE etrn_mirror_migration;
DEALLOCATE PREPARE etrn_mirror_migration;
