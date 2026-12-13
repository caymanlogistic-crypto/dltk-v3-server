NOT EXISTS (
    SELECT 1
    FROM table_definitions intl
    WHERE intl.slug IN ('international','international-requests') AND (
        e.payload->>'$._internationalPrivate'='true'
        OR e.payload->>'$.tableSlug'=intl.slug
        OR LEFT(e.payload->>'$.kind',14)='international-'
        OR e.payload->>'$.scopeTableId'=CAST(intl.id AS CHAR)
        OR e.payload->>'$.tableId'=CAST(intl.id AS CHAR)
        OR e.payload->>'$.layoutDefaultsKey'=CONCAT('table_layout_defaults_',intl.id)
        OR JSON_SEARCH(e.payload,'one',intl.slug,NULL,
            '$.bindings[*].tableSlug','$.viewChange.tables[*].slug','$.viewChange.statusTables[*]') IS NOT NULL
        OR JSON_CONTAINS(e.payload,JSON_QUOTE(CONCAT('table_layout_defaults_',intl.id)),
            '$.viewChange.systemLayouts')
        OR JSON_CONTAINS(e.payload,JSON_QUOTE(CONCAT('table_layout_defaults_',intl.id)),
            '$.viewChange.personalLayouts')
        OR EXISTS (
            SELECT 1 FROM catalog_bindings ib WHERE ib.table_id=intl.id AND (
                e.payload->>'$.catalogId'=CAST(ib.catalog_id AS CHAR)
                OR (e.event_type='directory.changed' AND e.payload->>'$.key' IN (
                    CAST(ib.catalog_id AS CHAR),CONCAT('directory_excel_order_',ib.catalog_id)))
                OR e.payload->>'$.layoutDefaultsKey'=CONCAT('catalog_layout_defaults_',ib.catalog_id)
                OR JSON_CONTAINS(e.payload,JSON_QUOTE(CONCAT('catalog_layout_defaults_',ib.catalog_id)),
                    '$.viewChange.systemLayouts')
                OR JSON_CONTAINS(e.payload,JSON_QUOTE(CONCAT('catalog_layout_defaults_',ib.catalog_id)),
                    '$.viewChange.personalLayouts')
            )
        )
        OR EXISTS (
            SELECT 1 FROM user_roles iur JOIN roles ir ON ir.id=iur.role_id
            WHERE ir.code IN ('directory_intl_senior_manager','directory_intl_logist','directory_intl_groupage')
                AND CAST(iur.user_id AS CHAR) IN (e.payload->>'$.actorId',e.payload->>'$._undoActor')
        )
    )
)
