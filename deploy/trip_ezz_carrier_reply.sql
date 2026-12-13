CREATE TABLE IF NOT EXISTS trip_ezz_carrier_replies (
  record_id BIGINT NOT NULL PRIMARY KEY,
  trip_snapshot CHAR(64) NOT NULL,
  post_attempted BOOLEAN NOT NULL DEFAULT FALSE,
  original_title_file VARCHAR(255) NULL,
  title_id VARCHAR(128) NULL,
  application_status ENUM('applied','review') NULL,
  application_message VARCHAR(500) NOT NULL DEFAULT '',
  CONSTRAINT trip_ezz_carrier_reply_fk FOREIGN KEY (record_id)
    REFERENCES trip_ezz_documents(record_id) ON DELETE CASCADE
);
