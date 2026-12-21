-- Keep the vehicle parameters of a verified carrier title for the matching ETrN.
SET @ezz_reply_transport_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='trip_ezz_carrier_replies' AND COLUMN_NAME='transport_details');
SET @ezz_reply_transport_ddl := IF(@ezz_reply_transport_column=0,
  'ALTER TABLE trip_ezz_carrier_replies ADD COLUMN transport_details JSON NULL', 'SELECT 1');
PREPARE ezz_reply_transport_ddl FROM @ezz_reply_transport_ddl;
EXECUTE ezz_reply_transport_ddl;
DEALLOCATE PREPARE ezz_reply_transport_ddl;
