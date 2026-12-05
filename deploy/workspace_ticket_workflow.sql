CREATE TABLE IF NOT EXISTS workspace_ticket_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    ticket_id BIGINT UNSIGNED NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    actor_name VARCHAR(255) NOT NULL,
    action VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    message TEXT NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY workspace_ticket_event_request (ticket_id, request_key),
    KEY workspace_ticket_event_history (ticket_id, id),
    CONSTRAINT workspace_ticket_event_ticket FOREIGN KEY (ticket_id) REFERENCES workspace_tickets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE workspace_tickets
    MODIFY status ENUM('new','in_progress','closed','awaiting_reply','answered','review','rework','accepted')
    NOT NULL DEFAULT 'new';
