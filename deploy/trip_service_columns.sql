START TRANSACTION;
SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE;

SET @trip_services_table = (SELECT id FROM table_definitions WHERE slug='vyvoz' AND is_demo=FALSE
    AND JSON_SEARCH(columns_json,'one','BL',NULL,'$[*].letter') IS NOT NULL);
SET @trip_services_added = 0;
UPDATE table_definitions SET columns_json=JSON_ARRAY_APPEND(columns_json,'$',JSON_OBJECT('letter','CJ','label','Представитель на досмотре','tripService',true))
WHERE id=@trip_services_table AND JSON_SEARCH(columns_json,'one','CJ',NULL,'$[*].letter') IS NULL;
SET @trip_services_added = @trip_services_added + ROW_COUNT();
UPDATE table_definitions SET columns_json=JSON_ARRAY_APPEND(columns_json,'$',JSON_OBJECT('letter','CK','label','КФК','tripService',true))
WHERE id=@trip_services_table AND JSON_SEARCH(columns_json,'one','CK',NULL,'$[*].letter') IS NULL;
SET @trip_services_added = @trip_services_added + ROW_COUNT();
UPDATE table_definitions SET columns_json=JSON_ARRAY_APPEND(columns_json,'$',JSON_OBJECT('letter','CL','label','Оформление телеграммы','tripService',true))
WHERE id=@trip_services_table AND JSON_SEARCH(columns_json,'one','CL',NULL,'$[*].letter') IS NULL;
SET @trip_services_added = @trip_services_added + ROW_COUNT();
UPDATE table_definitions SET columns_json=JSON_ARRAY_APPEND(columns_json,'$',JSON_OBJECT('letter','CM','label','Перемещение контейнера','tripService',true))
WHERE id=@trip_services_table AND JSON_SEARCH(columns_json,'one','CM',NULL,'$[*].letter') IS NULL;
SET @trip_services_added = @trip_services_added + ROW_COUNT();
UPDATE table_definitions SET columns_json=JSON_ARRAY_APPEND(columns_json,'$',JSON_OBJECT('letter','CN','label','Отмена / перенос слота','tripService',true))
WHERE id=@trip_services_table AND JSON_SEARCH(columns_json,'one','CN',NULL,'$[*].letter') IS NULL;
SET @trip_services_added = @trip_services_added + ROW_COUNT();

INSERT INTO change_history(actor_name,table_id,field_key,column_label,after_value,action,category,operation_id)
SELECT 'system',@trip_services_table,'BL','Терминальные услуги',JSON_OBJECT('columnsAdded',@trip_services_added),
    'import','metadata','trip_services_columns_v1'
WHERE @trip_services_added>0;

COMMIT;
