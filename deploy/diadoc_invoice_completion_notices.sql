CREATE TABLE IF NOT EXISTS diadoc_invoice_completion_notice_dismissals (
    user_id BIGINT UNSIGNED NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    package_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    dismissed_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (user_id,document_id,package_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
