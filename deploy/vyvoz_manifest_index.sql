-- MySQL 8.4. The regexp includes U+00A0, matching the unindexed list query.
SET @manifest_old_lock_timeout = @@SESSION.lock_wait_timeout;
SET SESSION lock_wait_timeout = 5;

SET @manifest_ddl = IF(EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='records' AND COLUMN_NAME='vyvoz_manifest_visible'
), 'DO 0',
    'ALTER TABLE records
       ADD COLUMN vyvoz_manifest_visible TINYINT GENERATED ALWAYS AS
         (metadata_zlib IS NULL OR REGEXP_LIKE(COALESCE(JSON_UNQUOTE(JSON_EXTRACT(values_json, ''$.S'')), ''''),
          CONVERT(0x5B5E5B3A73706163653A5DC2A05D USING utf8mb4))) VIRTUAL,
       ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE manifest_statement FROM @manifest_ddl;
EXECUTE manifest_statement;
DEALLOCATE PREPARE manifest_statement;

SET @manifest_ddl = IF(EXISTS (
    SELECT 1 FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='records' AND INDEX_NAME='idx_vyvoz_manifest_scan'
), 'DO 0',
    'ALTER TABLE records ADD INDEX idx_vyvoz_manifest_scan (table_id, archived, row_num, vyvoz_manifest_visible),
       ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE manifest_statement FROM @manifest_ddl;
EXECUTE manifest_statement;
DEALLOCATE PREPARE manifest_statement;

SET SESSION lock_wait_timeout = @manifest_old_lock_timeout;
