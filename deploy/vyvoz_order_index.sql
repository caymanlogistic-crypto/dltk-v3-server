-- MySQL 8.4. Apply after vyvoz_manifest_index.sql. The application falls back if the new index is absent or invisible.
SET @vyvoz_order_lock_timeout = @@SESSION.lock_wait_timeout;
SET SESSION lock_wait_timeout = 5;

SET @vyvoz_order_ddl = IF(EXISTS (
    SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
      AND TABLE_NAME='records' AND COLUMN_NAME='vyvoz_order_trip_date'
), 'DO 0',
   'ALTER TABLE records
      ADD COLUMN vyvoz_order_trip_date VARCHAR(256) GENERATED ALWAYS AS
        (LEFT(JSON_EXTRACT(values_json, ''$.F''), 256)) VIRTUAL,
      ADD COLUMN vyvoz_order_placement VARCHAR(11) GENERATED ALWAYS AS
        (LEFT(JSON_UNQUOTE(JSON_EXTRACT(values_json, ''$.tripClipboardDay'')), 11)) VIRTUAL,
      ADD COLUMN vyvoz_order_date_overflow TINYINT GENERATED ALWAYS AS
        (COALESCE(CHAR_LENGTH(JSON_EXTRACT(values_json, ''$.F'')) > 256, FALSE)) VIRTUAL,
      ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE vyvoz_order_statement FROM @vyvoz_order_ddl;
EXECUTE vyvoz_order_statement;
DEALLOCATE PREPARE vyvoz_order_statement;

SET @vyvoz_order_ddl = IF(EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
      AND TABLE_NAME='records' AND INDEX_NAME='idx_vyvoz_order_scan'
), 'DO 0',
    'ALTER TABLE records ADD INDEX idx_vyvoz_order_scan
       (table_id, archived, vyvoz_order_date_overflow, row_num, vyvoz_manifest_visible,
           vyvoz_order_trip_date, vyvoz_order_placement), ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE vyvoz_order_statement FROM @vyvoz_order_ddl;
EXECUTE vyvoz_order_statement;
DEALLOCATE PREPARE vyvoz_order_statement;

SET SESSION lock_wait_timeout = @vyvoz_order_lock_timeout;
