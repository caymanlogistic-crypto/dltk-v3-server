CREATE TABLE IF NOT EXISTS workspace_activity_minutes (
    minute_start BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    reading_mask BIGINT UNSIGNED NOT NULL,
    active_mask BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (minute_start, user_id)
) ENGINE=InnoDB;


CREATE TABLE IF NOT EXISTS workspace_activity_operation_days (
    work_date DATE NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(24) CHARACTER SET ascii NOT NULL,
    operations BIGINT UNSIGNED NOT NULL,
    changed_cells BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (work_date, user_id, kind)
) ENGINE=InnoDB;

INSERT IGNORE INTO workspace_meta (`key`,value) VALUES ('employee_activity_v1',CAST(UNIX_TIMESTAMP() AS JSON));
