CREATE TABLE IF NOT EXISTS workspace_tickets (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    author_id BIGINT UNSIGNED NOT NULL,
    author_name VARCHAR(255) NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    description TEXT NOT NULL,
    context JSON NOT NULL,
    status ENUM('new','in_progress','closed') NOT NULL DEFAULT 'new',
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    updated_by BIGINT UNSIGNED NULL,
    PRIMARY KEY (id),
    UNIQUE KEY workspace_tickets_request (author_id, request_key),
    KEY workspace_tickets_queue (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
