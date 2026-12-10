SET NAMES utf8mb4;
START TRANSACTION;
SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE;
SET @cancelled_seed = 'vyvoz_cancelled_status_v1';
SET @cancelled_name = 'ОТМЕНЕНО';
SET @cancelled_color = '#E7E7E7';
SET @cancelled_table = (SELECT id FROM table_definitions WHERE slug='vyvoz' AND is_demo=FALSE);
SET @cancelled_catalog = (SELECT c.id FROM catalogs c JOIN catalog_bindings b ON b.catalog_id=c.id
    WHERE c.kind='status' AND b.table_id=@cancelled_table AND b.field_key='A' LIMIT 1);
SET @cancelled_apply = @cancelled_catalog IS NOT NULL
    AND NOT EXISTS (SELECT 1 FROM workspace_meta WHERE `key`=@cancelled_seed);
SET @cancelled_id = (SELECT id FROM catalog_entries
    WHERE catalog_id=@cancelled_catalog AND normalized=LOWER(@cancelled_name));

INSERT INTO change_history(actor_name,table_id,column_label,before_value,after_value,action,category,operation_id)
SELECT 'system',@cancelled_table,'Статус рейса',JSON_OBJECT('id',id,'name',name,'color',color,'active',active),
    JSON_OBJECT('id',id,'name',@cancelled_name,'color',@cancelled_color,'active',1),'edit','catalog',@cancelled_seed
FROM catalog_entries WHERE id=@cancelled_id AND @cancelled_apply
    AND (BINARY name<>BINARY @cancelled_name OR NOT(color<=>@cancelled_color) OR NOT active);

UPDATE catalog_entries SET name=@cancelled_name,color=@cancelled_color,active=TRUE,revision=revision+1
WHERE id=@cancelled_id AND @cancelled_apply
    AND (BINARY name<>BINARY @cancelled_name OR NOT(color<=>@cancelled_color) OR NOT active);

INSERT INTO catalog_entries(catalog_id,name,normalized,color)
SELECT @cancelled_catalog,@cancelled_name,LOWER(@cancelled_name),@cancelled_color
WHERE @cancelled_apply AND @cancelled_id IS NULL;

INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id)
SELECT 'system',@cancelled_table,'Статус рейса',JSON_OBJECT('id',id,'name',name,'color',color,'active',active),
    'create','catalog',@cancelled_seed
FROM catalog_entries WHERE catalog_id=@cancelled_catalog AND normalized=LOWER(@cancelled_name)
    AND @cancelled_apply AND @cancelled_id IS NULL;

INSERT INTO workspace_meta (`key`,value)
SELECT @cancelled_seed,'true' WHERE @cancelled_apply;
COMMIT;
