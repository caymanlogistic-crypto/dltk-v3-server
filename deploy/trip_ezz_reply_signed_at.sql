-- Store the carrier signature time separately from the observation audit.
SET @ezz_reply_signed_at_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trip_ezz_carrier_replies' AND COLUMN_NAME='signed_at');
SET @ezz_reply_signed_at_ddl := IF(@ezz_reply_signed_at_column=0,
  'ALTER TABLE trip_ezz_carrier_replies ADD COLUMN signed_at DATETIME NULL', 'SELECT 1');
PREPARE ezz_reply_signed_at_ddl FROM @ezz_reply_signed_at_ddl;
EXECUTE ezz_reply_signed_at_ddl;
DEALLOCATE PREPARE ezz_reply_signed_at_ddl;
