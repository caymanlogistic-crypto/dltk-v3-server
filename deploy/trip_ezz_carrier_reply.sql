CREATE TABLE IF NOT EXISTS trip_ezz_carrier_replies (
  record_id BIGINT NOT NULL PRIMARY KEY,
  trip_snapshot CHAR(64) NOT NULL,
  pending_trip_snapshot CHAR(64) NULL,
  post_attempted BOOLEAN NOT NULL DEFAULT FALSE,
  post_content MEDIUMTEXT NULL,
  review_draft_json JSON NULL,
  review_kind ENUM('rejected','conflict') NULL,
  original_title_file VARCHAR(255) NULL,
  original_draft_id VARCHAR(128) NULL,
  title_id VARCHAR(128) NULL,
  application_status ENUM('applied','review') NULL,
  application_message VARCHAR(500) NOT NULL DEFAULT '',
  CONSTRAINT trip_ezz_carrier_reply_fk FOREIGN KEY (record_id)
    REFERENCES trip_ezz_documents(record_id) ON DELETE CASCADE
);
