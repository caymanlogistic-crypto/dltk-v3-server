CREATE TABLE IF NOT EXISTS workspace_trip_expense_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    record_id BIGINT UNSIGNED NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    actor_name VARCHAR(255) NOT NULL,
    request_id VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expense_minor BIGINT NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY workspace_expense_attempt_request (actor_id, request_id),
    KEY workspace_expense_attempt_record (record_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
