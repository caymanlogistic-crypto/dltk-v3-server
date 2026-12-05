CREATE TABLE IF NOT EXISTS workspace_ticket_max_outbox (
    ticket_id BIGINT UNSIGNED NOT NULL,
    next_attempt_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    sent_at DATETIME(6) NULL,
    message_id VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NULL,
    last_error VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    PRIMARY KEY (ticket_id),
    KEY workspace_ticket_max_pending (sent_at, next_attempt_at, ticket_id),
    CONSTRAINT workspace_ticket_max_ticket FOREIGN KEY (ticket_id) REFERENCES workspace_tickets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
