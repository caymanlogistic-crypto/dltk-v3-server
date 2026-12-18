-- Preserve the history of earlier revisions when an unsigned Diadoc draft is removed.
ALTER TABLE trip_ezz_transitions
  MODIFY state ENUM('draft','sent','accepted','rejected','rolled_back') NOT NULL;
-- Persist the exact signed request before contacting Diadoc, including on timeout.
SET @ezz_send_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trip_ezz_documents' AND COLUMN_NAME='send_pending_json');
SET @ezz_send_ddl := IF(@ezz_send_column=0,
  'ALTER TABLE trip_ezz_documents ADD COLUMN send_pending_json JSON NULL AFTER pending_json', 'SELECT 1');
PREPARE ezz_send_ddl FROM @ezz_send_ddl;
EXECUTE ezz_send_ddl;
DEALLOCATE PREPARE ezz_send_ddl;
