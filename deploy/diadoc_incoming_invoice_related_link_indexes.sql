ALTER TABLE diadoc_documents
    ADD INDEX diadoc_incoming_invoice_subordinate_entity (
        box_id, (CAST(JSON_EXTRACT(payload,'$.SubordinateDocumentIds[*].EntityId') AS CHAR(36) ARRAY))
    ),
    ADD INDEX diadoc_incoming_invoice_linked_entity (
        box_id, (CAST(JSON_EXTRACT(payload,'$.LinkedDocumentIds[*].EntityId') AS CHAR(36) ARRAY))
    );
