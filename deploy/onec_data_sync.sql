CREATE TABLE IF NOT EXISTS onec_sync_schedule (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    interval_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 5,
    version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    next_run_at DATETIME(6) NOT NULL,
    last_run_id BIGINT UNSIGNED NULL,
    last_success_at DATETIME(6) NULL,
    requested_by BIGINT UNSIGNED NULL,
    requested_name VARCHAR(255) NULL,
    CONSTRAINT onec_sync_interval CHECK (interval_minutes BETWEEN 1 AND 1440)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO onec_sync_schedule (id,next_run_at) VALUES (1,UTC_TIMESTAMP(6));

CREATE TABLE IF NOT EXISTS onec_data_records (
    resource VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    record_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    ref_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    record_date VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    payload JSON NOT NULL,
    payload_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (resource, record_key),
    KEY onec_data_by_date (resource, record_date, record_key),
    KEY onec_data_by_reference (resource, ref_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
