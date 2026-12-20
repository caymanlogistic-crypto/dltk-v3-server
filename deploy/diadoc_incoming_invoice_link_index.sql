CREATE INDEX diadoc_incoming_invoice_initial_entity ON diadoc_documents (
    box_id,
    (CAST(JSON_EXTRACT(payload,'$.InitialDocumentIds[*].EntityId') AS CHAR(36) ARRAY))
);
