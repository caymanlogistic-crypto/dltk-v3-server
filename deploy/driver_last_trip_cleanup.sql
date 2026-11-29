-- Optional for local snapshots that still carry the retired driver cache.
START TRANSACTION;
SELECT value INTO @driver_cleanup_marker FROM workspace_meta WHERE `key`='marker' FOR UPDATE;

UPDATE workspace_meta m
JOIN catalog_entries e ON m.`key`=CONCAT('driver_import_details_',e.id)
JOIN catalogs c ON c.id=e.catalog_id AND c.kind='fleet-drivers'
SET m.value=JSON_REMOVE(m.value,'$.lastTrip')
WHERE JSON_UNQUOTE(@driver_cleanup_marker)='dltk-workspace-v1'
    AND JSON_CONTAINS_PATH(m.value,'one','$.lastTrip')=1;

SET @driver_last_trip_removed=ROW_COUNT();
INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id)
SELECT 'system',id,'Реквизиты водителей',JSON_OBJECT('field','lastTrip','removed',@driver_last_trip_removed),
    'edit','catalog','driver-last-trip-clean'
FROM table_definitions WHERE slug='vyvoz' AND @driver_last_trip_removed>0;

COMMIT;
