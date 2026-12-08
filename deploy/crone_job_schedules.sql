CREATE TABLE IF NOT EXISTS crone_job_schedules (
    job_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    enabled TINYINT(1) NOT NULL DEFAULT 1,
    interval_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 5,
    version BIGINT UNSIGNED NOT NULL DEFAULT 1,
    next_run_at DATETIME(6) NOT NULL,
    last_run_id BIGINT UNSIGNED NULL,
    last_success_at DATETIME(6) NULL,
    requested_by BIGINT UNSIGNED NULL,
    requested_name VARCHAR(255) NULL,
    CONSTRAINT crone_schedule_interval CHECK (interval_minutes BETWEEN 1 AND 1440)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO crone_job_schedules
    (job_key, enabled, interval_minutes, version, next_run_at, last_run_id, last_success_at, requested_by, requested_name)
SELECT 'onec-sync', enabled, interval_minutes, version, next_run_at, last_run_id, last_success_at, requested_by, requested_name
FROM onec_sync_schedule WHERE id=1;
