ALTER TABLE trip_etrn_drafts
    ADD COLUMN diadoc_box_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN diadoc_message_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN diadoc_entity_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD UNIQUE KEY trip_etrn_diadoc_document (diadoc_box_id,diadoc_message_id);
