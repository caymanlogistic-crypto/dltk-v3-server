CREATE TABLE IF NOT EXISTS trip_ezz_documents (
  record_id BIGINT NOT NULL PRIMARY KEY,
  operation_id CHAR(36) NOT NULL UNIQUE,
  revision INT UNSIGNED NOT NULL DEFAULT 0,
  state ENUM('draft','sent','accepted','rejected') NULL,
  payload_json JSON NOT NULL,
  pending_json JSON NULL,
  send_pending_json JSON NULL,
  status_checked_at DATETIME(6) NULL,
  box_id CHAR(36) NULL,
  message_id VARCHAR(128) NULL,
  entity_id VARCHAR(128) NULL,
  title_id VARCHAR(128) NULL,
  external_uuid CHAR(36) NULL,
  reason VARCHAR(1000) NOT NULL DEFAULT '',
  CONSTRAINT trip_ezz_record_fk FOREIGN KEY (record_id) REFERENCES records(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS trip_ezz_transitions (
  record_id BIGINT NOT NULL,
  revision INT UNSIGNED NOT NULL,
  state ENUM('draft','sent','accepted','rejected','rolled_back') NOT NULL,
  reference_json JSON NOT NULL,
  reason VARCHAR(1000) NOT NULL DEFAULT '',
  observed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  PRIMARY KEY (record_id, revision),
  CONSTRAINT trip_ezz_transition_fk FOREIGN KEY (record_id) REFERENCES trip_ezz_documents(record_id) ON DELETE CASCADE
);
