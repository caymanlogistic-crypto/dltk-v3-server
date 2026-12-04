-- Optional, rebuildable projection of the imported Avtovyvoz comment. MySQL 8.4.
SET @vitrine_import_comment_lock_timeout = @@SESSION.lock_wait_timeout;
SET SESSION lock_wait_timeout = 5;

CREATE TABLE IF NOT EXISTS record_import_comment_display (
    record_id BIGINT NOT NULL,
    projection_version SMALLINT UNSIGNED NOT NULL,
    source_sha BINARY(32) NOT NULL,
    display_value LONGTEXT NULL,
    PRIMARY KEY (record_id),
    CONSTRAINT record_import_comment_display_record_fk FOREIGN KEY (record_id) REFERENCES records(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4;

SET SESSION lock_wait_timeout = @vitrine_import_comment_lock_timeout;
