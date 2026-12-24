START TRANSACTION;
SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE;
SET @ezz_table = (SELECT id FROM table_definitions WHERE slug='vyvoz' AND is_demo=FALSE);
SET @ezz_new = NOT EXISTS (SELECT 1 FROM catalogs WHERE kind='ezz-statuses');
INSERT INTO catalogs(title,scope,kind)
SELECT 'Статусы ЭЗЗ','local','ezz-statuses' WHERE @ezz_new AND @ezz_table IS NOT NULL;
SET @ezz_catalog = (SELECT id FROM catalogs WHERE kind='ezz-statuses');
INSERT IGNORE INTO catalog_bindings(catalog_id,table_id,field_key)
SELECT @ezz_catalog,@ezz_table,'EZS' WHERE @ezz_catalog IS NOT NULL AND @ezz_table IS NOT NULL;
INSERT INTO catalog_entries(catalog_id,name,normalized,color)
SELECT @ezz_catalog,label,code,fill FROM (
    SELECT 1 AS position, 'saving' AS code, 'Сохраняем черновик' AS label, '#F7F2D2' AS fill
    UNION ALL SELECT 2, 'draft', 'Черновик в Диадоке', '#F7F2D2'
    UNION ALL SELECT 3, 'sending', 'Проверяем отправку ЭЗЗ', '#F7E1CB'
    UNION ALL SELECT 4, 'sent', 'Передана перевозчику', '#D8E6F4'
    UNION ALL SELECT 5, 'accepted', 'Подписана перевозчиком', '#DCEAD4'
    UNION ALL SELECT 6, 'rejected', 'Отклонена перевозчиком', '#F4D9DA'
    UNION ALL SELECT 7, 'archived', 'Оформлена в архиве', '#E7E7E7'
    UNION ALL SELECT 8, 'cancelled', 'Рейс отменён', '#F4D9DA'
    UNION ALL SELECT 9, 'no_carrier', 'Выберите перевозчика', '#F4D9DA'
    UNION ALL SELECT 10, 'no_date', 'Укажите дату загрузки', '#F4D9DA'
    UNION ALL SELECT 11, 'no_container', 'Укажите контейнер', '#F4D9DA'
    UNION ALL SELECT 12, 'prepare', 'Подготовить черновик', NULL
    UNION ALL SELECT 13, 'preview', 'Предпросмотр ЭЗЗ', NULL
    UNION ALL SELECT 14, 'offline', 'Испытательный контур не подключён', '#F4D9DA'
    UNION ALL SELECT 15, 'no_access', 'Нет права на подготовку', '#F4D9DA'
    UNION ALL SELECT 16, 'preparing', 'Подготовка черновика', NULL
    UNION ALL SELECT 17, 'sending_now', 'Отправка ЭЗЗ…', NULL
) AS statuses WHERE @ezz_new AND @ezz_catalog IS NOT NULL ORDER BY position;
INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id)
SELECT 'system',@ezz_table,'Статусы ЭЗЗ',JSON_OBJECT('catalogId',@ezz_catalog,'entries',17),
    'import','catalog','ezz_status_directory_v1'
WHERE @ezz_new AND @ezz_catalog IS NOT NULL;
SET @ezz_blocking_colors = @ezz_catalog IS NOT NULL AND NOT EXISTS (
    SELECT 1 FROM workspace_meta WHERE `key`='ezz_status_blocking_colors_v1'
);
UPDATE catalog_entries
SET color='#F4D9DA', revision=revision+1
WHERE @ezz_blocking_colors AND NOT @ezz_new AND catalog_id=@ezz_catalog AND active=TRUE AND color IS NULL
    AND normalized IN ('cancelled','no_carrier','no_date','no_container','offline','no_access');
SET @ezz_changed = ROW_COUNT();
INSERT INTO workspace_meta (`key`,value)
SELECT 'ezz_status_blocking_colors_v1','true' WHERE @ezz_blocking_colors;
INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id)
SELECT 'system',@ezz_table,'Статусы ЭЗЗ',JSON_OBJECT('catalogId',@ezz_catalog,'updatedColors',@ezz_changed),
    'import','catalog','ezz_status_blocking_colors_v1' WHERE @ezz_changed>0;
INSERT IGNORE INTO catalog_entries(catalog_id,name,normalized,color)
SELECT @ezz_catalog,'Замена','replacement','#F4D9DA' WHERE @ezz_catalog IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM catalog_entries present WHERE present.catalog_id=@ezz_catalog AND present.normalized='replacement');
SET @ezz_replacement_added = ROW_COUNT();
INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id)
SELECT 'system',@ezz_table,'Статусы ЭЗЗ',JSON_OBJECT('catalogId',@ezz_catalog,'status','replacement'),
    'import','catalog','ezz_replacement_status_v1' WHERE @ezz_replacement_added>0;
INSERT IGNORE INTO catalog_entries(catalog_id,name,normalized,color)
SELECT @ezz_catalog,'Расхождение','discrepancy','#F7E1CB' WHERE @ezz_catalog IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM catalog_entries present WHERE present.catalog_id=@ezz_catalog AND present.normalized='discrepancy');
SET @ezz_discrepancy_added = ROW_COUNT();
INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id)
SELECT 'system',@ezz_table,'Статусы ЭЗЗ',JSON_OBJECT('catalogId',@ezz_catalog,'status','discrepancy'),
    'import','catalog','ezz_discrepancy_status_v1' WHERE @ezz_discrepancy_added>0;
COMMIT;
