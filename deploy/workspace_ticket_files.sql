CREATE TABLE IF NOT EXISTS workspace_ticket_files (
    ticket_id BIGINT UNSIGNED NOT NULL,
    position TINYINT UNSIGNED NOT NULL,
    filename VARCHAR(180) NOT NULL,
    mime VARCHAR(80) CHARACTER SET ascii NOT NULL,
    sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    contents MEDIUMBLOB NOT NULL,
    PRIMARY KEY (ticket_id, position),
    CONSTRAINT workspace_ticket_files_ticket FOREIGN KEY (ticket_id) REFERENCES workspace_tickets (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
