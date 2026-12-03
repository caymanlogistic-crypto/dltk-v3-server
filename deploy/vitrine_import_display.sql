-- Optional, rebuildable projection of historical cell formatting. MySQL 8.4.
SET @vitrine_import_display_lock_timeout = @@SESSION.lock_wait_timeout;
SET SESSION lock_wait_timeout = 5;

CREATE TABLE IF NOT EXISTS record_import_display (
    record_id BIGINT NOT NULL,
    projection_version SMALLINT UNSIGNED NOT NULL,
    source_sha BINARY(32) NOT NULL,
    payload JSON NOT NULL,
    PRIMARY KEY (record_id),
    CONSTRAINT record_import_display_record_fk FOREIGN KEY (record_id) REFERENCES records(id) ON DELETE CASCADE,
    CONSTRAINT record_import_display_object CHECK (JSON_TYPE(payload) = 'OBJECT')
) ENGINE=InnoDB;

SET SESSION lock_wait_timeout = @vitrine_import_display_lock_timeout;
