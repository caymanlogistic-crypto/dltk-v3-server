-- Throttle read-only Diadoc status checks across all active browsers.
SET @ezz_status_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trip_ezz_documents' AND COLUMN_NAME='status_checked_at');
SET @ezz_status_ddl := IF(@ezz_status_column=0,
  'ALTER TABLE trip_ezz_documents ADD COLUMN status_checked_at DATETIME(6) NULL AFTER send_pending_json', 'SELECT 1');
PREPARE ezz_status_ddl FROM @ezz_status_ddl;
EXECUTE ezz_status_ddl;
DEALLOCATE PREPARE ezz_status_ddl;
