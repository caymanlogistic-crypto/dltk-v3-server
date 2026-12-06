CREATE TABLE IF NOT EXISTS workspace_trip_expense_max_outbox (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    row_num INT UNSIGNED NOT NULL,
    actor_name VARCHAR(255) NOT NULL,
    next_attempt_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    sent_at DATETIME(6) NULL,
    message_id VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NULL,
    last_error VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (id),
    KEY workspace_trip_expense_max_pending (sent_at, next_attempt_at, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
