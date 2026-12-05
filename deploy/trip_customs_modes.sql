SET NAMES utf8mb4;
START TRANSACTION;
SELECT value FROM workspace_meta WHERE `key`='marker' FOR UPDATE;

SET @mode_table = (SELECT id FROM table_definitions WHERE slug='vyvoz' AND is_demo=FALSE
    AND JSON_SEARCH(columns_json,'one','AZ',NULL,'$[*].letter') IS NOT NULL);
SET @mode_compatible = @mode_table IS NOT NULL AND NOT EXISTS (
    SELECT 1 FROM catalog_bindings b JOIN catalogs c ON c.id=b.catalog_id
    WHERE b.table_id=@mode_table AND b.field_key='AZ' AND c.kind<>'trip-customs-modes'
);
SET @mode_catalog = COALESCE(
    (SELECT MIN(b.catalog_id) FROM catalog_bindings b JOIN catalogs c ON c.id=b.catalog_id
        WHERE b.table_id=@mode_table AND b.field_key='AZ' AND c.kind='trip-customs-modes'),
    (SELECT MIN(id) FROM catalogs WHERE kind='trip-customs-modes' AND scope='local')
);
SET @mode_new_catalog = @mode_compatible AND @mode_catalog IS NULL;
INSERT INTO catalogs(title,scope,kind)
SELECT 'Режим','local','trip-customs-modes' WHERE @mode_new_catalog;
SET @mode_catalog = IF(@mode_new_catalog,LAST_INSERT_ID(),@mode_catalog);

-- A Windows client once decoded the UTF-8 seed as CP866. Match its exact stored bytes.
UPDATE catalogs SET title='Режим'
WHERE @mode_compatible AND id=@mode_catalog
    AND BINARY title=X'E295A8D0B0E295A8E295A1E295A8E295A2E295A8E29595E295A8E2959D';
SET @mode_title_repaired = ROW_COUNT();

UPDATE catalog_entries damaged
JOIN (
    SELECT 'ГТД' AS name,X'E295A8D0A3E295A8D0B2E295A8D0A4' AS old_name,
        X'E295A8D183E295A8D0B2E295A8D184' AS old_normalized
    UNION ALL SELECT 'ВТТ',X'E295A8D0A2E295A8D0B2E295A8D0B2',X'E295A8D182E295A8D0B2E295A8D0B2'
) repair ON BINARY damaged.name=repair.old_name AND BINARY damaged.normalized=repair.old_normalized
LEFT JOIN catalog_entries clean ON clean.catalog_id=damaged.catalog_id AND clean.normalized=LOWER(repair.name)
SET damaged.name=repair.name,damaged.normalized=LOWER(repair.name),damaged.revision=damaged.revision+1
WHERE @mode_compatible AND damaged.catalog_id=@mode_catalog AND clean.id IS NULL;
SET @mode_entries_repaired = ROW_COUNT();

INSERT INTO catalog_bindings(catalog_id,table_id,field_key)
SELECT @mode_catalog,@mode_table,'AZ'
WHERE @mode_compatible AND NOT EXISTS (
    SELECT 1 FROM catalog_bindings WHERE table_id=@mode_table AND field_key='AZ' AND catalog_id=@mode_catalog
);
SET @mode_binding_added = ROW_COUNT();

INSERT INTO catalog_entries(catalog_id,name,normalized,color)
SELECT @mode_catalog,entry.name,LOWER(entry.name),NULL
FROM (SELECT 'ГТД' AS name UNION ALL SELECT 'ВТТ') AS entry
WHERE @mode_compatible AND NOT EXISTS (
    SELECT 1 FROM catalog_entries WHERE catalog_id=@mode_catalog AND normalized=LOWER(entry.name)
);
SET @mode_entries_added = ROW_COUNT();

INSERT INTO change_history(actor_name,table_id,field_key,column_label,after_value,action,category,operation_id)
SELECT 'system',@mode_table,'AZ','ГТД/ВТТ',
    JSON_OBJECT('catalogId',@mode_catalog,'bindingAdded',@mode_binding_added,'entriesAdded',@mode_entries_added,
        'titleRepaired',@mode_title_repaired,'entriesRepaired',@mode_entries_repaired),
    'import','catalog','trip_customs_modes_v1'
WHERE @mode_new_catalog OR @mode_binding_added>0 OR @mode_entries_added>0
    OR @mode_title_repaired>0 OR @mode_entries_repaired>0;

SELECT @mode_compatible AS compatible,@mode_catalog AS catalog_id,@mode_entries_added AS entries_added,
    @mode_title_repaired AS title_repaired,@mode_entries_repaired AS entries_repaired;
COMMIT;
