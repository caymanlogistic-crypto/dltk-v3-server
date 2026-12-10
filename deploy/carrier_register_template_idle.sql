SET NAMES utf8mb4;
START TRANSACTION;
SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE;

SET @register_id = (SELECT MIN(id) FROM catalogs WHERE kind='carrier-register-template');
SET @fields_key = CONCAT('carrier_register_template_fields_',@register_id);
SET @order_key = CONCAT('directory_excel_order_',@register_id);
SET @can_add = @register_id IS NOT NULL AND JSON_SEARCH(
    COALESCE((SELECT value FROM workspace_meta WHERE `key`=@fields_key),JSON_OBJECT()),
    'one','idle-overweight') IS NULL;

INSERT INTO catalog_entries(catalog_id,name,normalized,color)
SELECT @register_id,'Простой','простой',NULL WHERE @can_add
ON DUPLICATE KEY UPDATE id=id;

SET @idle_id = (SELECT id FROM catalog_entries WHERE catalog_id=@register_id AND normalized='простой');
INSERT INTO workspace_meta(`key`,value)
SELECT @fields_key,JSON_OBJECT(CAST(@idle_id AS CHAR),'idle-overweight') WHERE @can_add AND @idle_id IS NOT NULL
ON DUPLICATE KEY UPDATE value=JSON_SET(value,CONCAT('$."',@idle_id,'"'),'idle-overweight');

INSERT INTO workspace_meta(`key`,value)
SELECT @order_key,JSON_ARRAY(@idle_id) WHERE @can_add AND @idle_id IS NOT NULL
ON DUPLICATE KEY UPDATE value=IF(JSON_CONTAINS(value,CAST(@idle_id AS JSON)),value,JSON_ARRAY_APPEND(value,'$',@idle_id));

INSERT INTO change_history(actor_name,column_label,after_value,action,category,operation_id)
SELECT 'system','Шаблон реестра рейсов для перевозчика',
    JSON_OBJECT('catalogId',@register_id,'column','Простой'),
    'edit','catalog','carrier_register_template_idle_v1'
WHERE @can_add AND @idle_id IS NOT NULL;
COMMIT;
