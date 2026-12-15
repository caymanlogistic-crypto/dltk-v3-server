SET @diadoc_notice_column = IF(EXISTS(
    SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
        AND table_name='diadoc_invoice_approvals' AND column_name='notify_recipient'
), 'DO 0', 'ALTER TABLE diadoc_invoice_approvals ADD COLUMN notify_recipient BOOLEAN NOT NULL DEFAULT FALSE');
PREPARE diadoc_notice_column_stmt FROM @diadoc_notice_column;
EXECUTE diadoc_notice_column_stmt;
DEALLOCATE PREPARE diadoc_notice_column_stmt;

CREATE TABLE IF NOT EXISTS diadoc_invoice_notice_receipts (
    user_id BIGINT NOT NULL,
    document_id BIGINT UNSIGNED NOT NULL,
    approved_at DATETIME(6) NOT NULL,
    flags TINYINT UNSIGNED NOT NULL,
    claim_token CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    claim_until DATETIME(6) NULL,
    PRIMARY KEY (user_id,document_id),
    CONSTRAINT diadoc_notice_receipt_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT diadoc_notice_receipt_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
