-- Preserve the history of earlier revisions when an unsigned Diadoc draft is removed.
ALTER TABLE trip_ezz_transitions
  MODIFY state ENUM('draft','sent','accepted','rejected','rolled_back') NOT NULL;
