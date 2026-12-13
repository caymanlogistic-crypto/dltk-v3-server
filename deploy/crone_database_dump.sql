INSERT IGNORE INTO crone_job_schedules (job_key, enabled, interval_minutes, next_run_at)
VALUES ('database-dump', 1, 120, UTC_TIMESTAMP(6));
