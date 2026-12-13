INSERT IGNORE INTO crone_job_schedules (job_key, enabled, interval_minutes, next_run_at)
VALUES ('database-dump', 1, 60, UTC_TIMESTAMP(6));
