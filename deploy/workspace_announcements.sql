CREATE TABLE IF NOT EXISTS workspace_announcements (
    id BIGINT NOT NULL AUTO_INCREMENT,
    author_id BIGINT NOT NULL,
    author_name VARCHAR(160) NOT NULL,
    request_key CHAR(32) NOT NULL,
    request_fingerprint CHAR(64) NOT NULL,
    title VARCHAR(120) NOT NULL,
    body TEXT NOT NULL,
    body_html TEXT NULL,
    tone ENUM('info','warning','danger','success') NOT NULL,
    audience JSON NOT NULL,
    requires_ack BOOLEAN NOT NULL DEFAULT FALSE,
    publish_at DATETIME(6) NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    cancelled_at DATETIME(6) NULL,
    cancelled_by BIGINT NULL,
    revision INT NOT NULL DEFAULT 1,
    PRIMARY KEY (id),
    UNIQUE KEY announcement_request (author_id,request_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS workspace_announcement_recipients (
    announcement_id BIGINT NOT NULL,
    user_id BIGINT NOT NULL,
    recipient_name VARCHAR(160) NOT NULL,
    shown_at DATETIME(6) NULL,
    dismissed_at DATETIME(6) NULL,
    acknowledged_at DATETIME(6) NULL,
    PRIMARY KEY (announcement_id,user_id),
    KEY announcement_inbox (user_id,dismissed_at,announcement_id),
    CONSTRAINT announcement_recipient_message FOREIGN KEY (announcement_id)
        REFERENCES workspace_announcements(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
