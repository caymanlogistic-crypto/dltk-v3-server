-- MySQL 8.4. Apply after vyvoz_manifest_index.sql and vyvoz_order_index.sql.
-- NULL keeps a record in the legacy candidate set. PHP still resolves every candidate's display day.
SET @vyvoz_order_day_lock_timeout = @@SESSION.lock_wait_timeout;
SET SESSION lock_wait_timeout = 5;

SET @vyvoz_order_day_ddl = IF(EXISTS (
    SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
      AND TABLE_NAME='records' AND COLUMN_NAME='vyvoz_order_known_day'
), 'DO 0',
   'ALTER TABLE records ADD COLUMN vyvoz_order_known_day VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin
       GENERATED ALWAYS AS (
         CASE
           WHEN COALESCE(vyvoz_order_placement, '''') NOT IN ('''', ''null'') OR vyvoz_order_date_overflow THEN NULL
           WHEN vyvoz_order_trip_date IS NULL OR vyvoz_order_trip_date IN (''null'', ''""'') THEN ''undated''
           WHEN CHAR_LENGTH(vyvoz_order_trip_date)=12 AND REGEXP_LIKE(vyvoz_order_trip_date, ''^"20[0-9]{2}-[0-9]{2}-[0-9]{2}"$'', ''c'')
             THEN SUBSTRING(vyvoz_order_trip_date, 2, 10)
           WHEN CHAR_LENGTH(vyvoz_order_trip_date)=12 AND REGEXP_LIKE(vyvoz_order_trip_date, ''^"[0-9]{2}[.][0-9]{2}[.]20[0-9]{2}"$'', ''c'')
             THEN CONCAT(SUBSTRING(vyvoz_order_trip_date, 8, 4), ''-'', SUBSTRING(vyvoz_order_trip_date, 5, 2), ''-'', SUBSTRING(vyvoz_order_trip_date, 2, 2))
           WHEN CHAR_LENGTH(vyvoz_order_trip_date)=10 AND REGEXP_LIKE(vyvoz_order_trip_date, ''^"[0-9]{2}[.][0-9]{2}[.][0-9]{2}"$'', ''c'')
             THEN CONCAT(''20'', SUBSTRING(vyvoz_order_trip_date, 8, 2), ''-'', SUBSTRING(vyvoz_order_trip_date, 5, 2), ''-'', SUBSTRING(vyvoz_order_trip_date, 2, 2))
           WHEN CHAR_LENGTH(vyvoz_order_trip_date)=8 AND REGEXP_LIKE(vyvoz_order_trip_date, ''^"[0-9]{6}"$'', ''c'')
             THEN CONCAT(''20'', SUBSTRING(vyvoz_order_trip_date, 6, 2), ''-'', SUBSTRING(vyvoz_order_trip_date, 4, 2), ''-'', SUBSTRING(vyvoz_order_trip_date, 2, 2))
           WHEN JSON_TYPE(JSON_EXTRACT(values_json, ''$.F'')) IN (''INTEGER'', ''DOUBLE'', ''DECIMAL'')
             THEN CASE WHEN CAST(vyvoz_order_trip_date AS DOUBLE)>=36526 AND CAST(vyvoz_order_trip_date AS DOUBLE)<73051
               THEN CAST(DATE_ADD(DATE ''1899-12-30'', INTERVAL FLOOR(CAST(vyvoz_order_trip_date AS DOUBLE)) DAY) AS CHAR)
             END
         END
       ) VIRTUAL, ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE vyvoz_order_day_statement FROM @vyvoz_order_day_ddl;
EXECUTE vyvoz_order_day_statement;
DEALLOCATE PREPARE vyvoz_order_day_statement;

SET @vyvoz_order_day_ddl = IF(EXISTS (
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
      AND TABLE_NAME='records' AND INDEX_NAME='idx_vyvoz_order_day'
), 'DO 0',
   'ALTER TABLE records ADD INDEX idx_vyvoz_order_day
       (table_id, archived, vyvoz_order_known_day, vyvoz_order_date_overflow, row_num, vyvoz_manifest_visible,
           vyvoz_order_trip_date, vyvoz_order_placement), ALGORITHM=INPLACE, LOCK=NONE'
);
PREPARE vyvoz_order_day_statement FROM @vyvoz_order_day_ddl;
EXECUTE vyvoz_order_day_statement;
DEALLOCATE PREPARE vyvoz_order_day_statement;

SET SESSION lock_wait_timeout = @vyvoz_order_day_lock_timeout;
