CREATE TABLE IF NOT EXISTS incoming_invoice_manual_packages (
    document_id BIGINT UNSIGNED PRIMARY KEY,
    invoice_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    buyer_inn VARCHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    uploaded_by BIGINT UNSIGNED NOT NULL,
    invoice_facts JSON NOT NULL,
    closing_documents JSON NOT NULL,
    uploaded_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE KEY incoming_invoice_manual_identity (invoice_key,buyer_inn),
    CONSTRAINT incoming_invoice_manual_document FOREIGN KEY (document_id) REFERENCES diadoc_documents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS incoming_invoice_manual_closings (
    closing_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    document_id BIGINT UNSIGNED NOT NULL,
    KEY incoming_invoice_manual_closing_document (document_id),
    CONSTRAINT incoming_manual_closing_package FOREIGN KEY (document_id)
        REFERENCES incoming_invoice_manual_packages(document_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Preserve every existing package. If earlier packages shared a closing document,
-- reserve it to the first imported package and leave the other package for review.
INSERT IGNORE INTO incoming_invoice_manual_closings (closing_key, document_id)
SELECT SHA2(CONCAT(doc.kind, CHAR(0), doc.seller_inn, CHAR(0), doc.buyer_inn, CHAR(0),
    UPPER(REGEXP_REPLACE(doc.doc_number,'[[:space:]]','')), CHAR(0), doc.doc_date),256), pack.document_id
FROM incoming_invoice_manual_packages pack
JOIN JSON_TABLE(pack.closing_documents, '$[*]' COLUMNS (
    kind VARCHAR(8) PATH '$.kind',
    seller_inn VARCHAR(12) PATH '$.sellerInn',
    buyer_inn VARCHAR(12) PATH '$.buyerInn',
    doc_number VARCHAR(80) PATH '$.number',
    doc_date VARCHAR(10) PATH '$.date'
)) doc
WHERE doc.kind IN ('act','upd') AND doc.seller_inn IS NOT NULL AND doc.buyer_inn IS NOT NULL
    AND doc.doc_number IS NOT NULL AND doc.doc_date IS NOT NULL
ORDER BY pack.document_id;
