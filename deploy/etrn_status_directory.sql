SET NAMES utf8mb4;

SET @etrn_snapshot_migration=IF(
    EXISTS(
        SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='kontur_logistics_transportations' AND COLUMN_NAME='etrn_status_snapshot'
    ),
    'DO 0',
    'ALTER TABLE kontur_logistics_transportations ADD COLUMN etrn_status_snapshot JSON NULL, ALGORITHM=INSTANT'
);
PREPARE etrn_snapshot_migration FROM @etrn_snapshot_migration;
EXECUTE etrn_snapshot_migration;
DEALLOCATE PREPARE etrn_snapshot_migration;

START TRANSACTION;
SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE;
SET @etrn_table=(SELECT id FROM table_definitions WHERE slug='vyvoz' AND is_demo=FALSE);
SET @etrn_new=NOT EXISTS (SELECT 1 FROM catalogs WHERE kind='etrn-auto-statuses');
INSERT INTO catalogs(title,scope,kind)
SELECT 'ЭТРН (А)','local','etrn-auto-statuses' WHERE @etrn_new AND @etrn_table IS NOT NULL;
SET @etrn_catalog=(SELECT id FROM catalogs WHERE kind='etrn-auto-statuses');
INSERT IGNORE INTO catalog_bindings(catalog_id,table_id,field_key)
SELECT @etrn_catalog,@etrn_table,'DY' WHERE @etrn_catalog IS NOT NULL AND @etrn_table IS NOT NULL;
INSERT IGNORE INTO catalog_entries(catalog_id,name,normalized,color)
SELECT @etrn_catalog,label,code,fill FROM (
    SELECT 'Черновик' AS label,'draft' AS code,'#F7F2D2' AS fill
    UNION ALL SELECT 'На проверке','checking','#F7E1CB'
    UNION ALL SELECT 'Ждём водителя','waiting-driver','#D8E6F4'
    UNION ALL SELECT 'Ждём перевозчика','waiting-carrier','#D8E6F4'
    UNION ALL SELECT 'Ждём получателя','waiting-consignee','#D8E6F4'
    UNION ALL SELECT 'Переадресовка','readdressing','#D8E6F4'
    UNION ALL SELECT 'Частичная приёмка','partial','#F7E1CB'
    UNION ALL SELECT 'Завершена','completed','#DCEAD4'
    UNION ALL SELECT 'Отказ в приёме','reception-rejected','#F4D9DA'
    UNION ALL SELECT 'Отказ в приёмке','delivery-rejected','#F4D9DA'
    UNION ALL SELECT 'Ошибка подписи','signature-error','#F4D9DA'
    UNION ALL SELECT 'Аннулирована','revoked','#F4D9DA'
    UNION ALL SELECT 'Черновик удалён','draft-deleted','#F4D9DA'
    UNION ALL SELECT 'Статус уточняется','observed','#E7E7E7'
) AS statuses WHERE @etrn_catalog IS NOT NULL;
SET @etrn_added=ROW_COUNT();
INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id)
SELECT 'system',@etrn_table,'ЭТРН (А)',JSON_OBJECT('catalogId',@etrn_catalog,'entries',@etrn_added),
    'import','catalog','etrn_status_directory_v1' WHERE @etrn_new AND @etrn_added>0;
COMMIT;
