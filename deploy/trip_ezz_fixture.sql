CREATE TABLE IF NOT EXISTS trip_ezz_fixture_messages (
  operation_id CHAR(36) NOT NULL PRIMARY KEY,
  revision INT UNSIGNED NOT NULL,
  state ENUM('draft','sent','accepted','rejected') NOT NULL,
  payload_json JSON NOT NULL,
  box_id CHAR(36) NOT NULL,
  message_id CHAR(36) NOT NULL,
  entity_id CHAR(36) NOT NULL,
  title_id CHAR(36) NOT NULL,
  external_uuid CHAR(36) NOT NULL,
  reason VARCHAR(1000) NOT NULL DEFAULT ''
);
