CREATE TABLE IF NOT EXISTS integration_connection_journal (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    actor_id BIGINT UNSIGNED NOT NULL,
    actor_name VARCHAR(255) NOT NULL,
    source VARCHAR(180) NOT NULL,
    outcome VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    duration_ms INT UNSIGNED NOT NULL,
    parameters_json JSON NOT NULL,
    checks_json JSON NOT NULL,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
