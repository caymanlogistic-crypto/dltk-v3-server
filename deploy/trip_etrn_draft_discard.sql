ALTER TABLE trip_etrn_drafts
    MODIFY COLUMN phase ENUM('local','pending','linked','external','discarded') NOT NULL;
