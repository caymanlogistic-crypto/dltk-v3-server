SET NAMES utf8mb4;
START TRANSACTION;
SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE;

SET @register_table = (SELECT id FROM table_definitions WHERE slug='vyvoz' AND is_demo=FALSE);
SET @register_seed = @register_table IS NOT NULL AND NOT EXISTS (
    SELECT 1 FROM catalogs WHERE kind='carrier-register-template'
);

INSERT INTO catalogs(title,scope,kind)
SELECT 'Шаблон реестра рейсов для перевозчика','local','carrier-register-template'
WHERE @register_seed;

SET @register_catalog = IF(@register_seed,LAST_INSERT_ID(),NULL);
INSERT INTO catalog_bindings(catalog_id,table_id,field_key)
SELECT @register_catalog,@register_table,'' WHERE @register_seed;

CREATE TEMPORARY TABLE carrier_register_template_columns (
    position INT PRIMARY KEY,
    label VARCHAR(160) NOT NULL,
    field_code VARCHAR(24) NOT NULL
) DEFAULT CHARSET=utf8mb4;

INSERT INTO carrier_register_template_columns(position,label,field_code) VALUES
    (1,'#','number'), (2,'Постановка','E'), (3,'Дата выгрузки','F'),
    (4,'Время','G'), (5,'Номер ктк','H'), (6,'Тип','I'), (7,'Вес','J'),
    (8,'Выгрузка','K'), (9,'Сдача','M'), (10,'АМ','O'), (11,'ФИО','P'), (12,'Ставка','Y'), (13,'Простой','idle-overweight');

INSERT INTO catalog_entries(catalog_id,name,normalized,color)
SELECT @register_catalog,label,LOWER(label),NULL FROM carrier_register_template_columns
WHERE @register_seed ORDER BY position;

INSERT INTO workspace_meta(`key`,value)
SELECT CONCAT('directory_excel_order_',@register_catalog),
    CONCAT('[',GROUP_CONCAT(e.id ORDER BY fields.position),']')
FROM carrier_register_template_columns fields
JOIN catalog_entries e ON e.catalog_id=@register_catalog AND e.name=fields.label
HAVING COUNT(*)>0;

INSERT INTO workspace_meta(`key`,value)
SELECT CONCAT('carrier_register_template_fields_',@register_catalog),JSON_OBJECTAGG(e.id,fields.field_code)
FROM carrier_register_template_columns fields
JOIN catalog_entries e ON e.catalog_id=@register_catalog AND e.name=fields.label
HAVING COUNT(*)>0;

INSERT INTO change_history(actor_name,table_id,column_label,after_value,action,category,operation_id)
SELECT 'system',@register_table,'Шаблон реестра рейсов для перевозчика',
    JSON_OBJECT('catalogId',@register_catalog,'columnCount',13),
    'create','catalog','carrier_register_template_v1'
WHERE @register_seed;

DROP TEMPORARY TABLE carrier_register_template_columns;
COMMIT;
