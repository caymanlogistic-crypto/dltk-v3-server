<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceUndo.php';

function workspace_international_catalog_owner(int $catalog): int {
    return $catalog===27 ? 1 : 0;
}

function scope_change(string $table,?array $before,?array $after): array {
    return ['table_name'=>$table,'before_row'=>$before===null ? null : json_encode($before),
        'after_row'=>$after===null ? null : json_encode($after)];
}

function wquery(string $sql,array $args=[]): ArrayIterator {
    if ($sql==="SELECT id FROM table_definitions WHERE slug='vyvoz'") {
        return new class extends ArrayIterator {
            public function fetchColumn(): int { return 1; }
        };
    }
    $recordOwners=[22=>1,33=>7];
    if (str_starts_with($sql,'SELECT id,table_id FROM records')) {
        $records=[];
        foreach ($args as $id) {
            if (isset($recordOwners[$id])) $records[]=['id'=>$id,'table_id'=>$recordOwners[$id]];
        }
        return new ArrayIterator($records);
    }
    if (!str_starts_with($sql,'SELECT table_name,before_row,after_row FROM workspace_undo_changes')) {
        throw new RuntimeException($sql);
    }
    return new ArrayIterator($GLOBALS['scopeChanges']);
}

function scope_check(array $changes,int $expected): void {
    $GLOBALS['scopeChanges']=$changes;
    $result=workspace_undo_scope_table_id(10);
    if ($result!==$expected) throw new RuntimeException("Expected $expected, got $result");
}

$international=scope_change('records',['table_id'=>'1'],['table_id'=>'1']);
$avtoNote=scope_change('cell_versions',null,['record_id'=>'33','field_key'=>'V']);
scope_check([$international,scope_change('cell_versions',null,['record_id'=>'22'])],1);
scope_check([$avtoNote],7);
scope_check([$international,$avtoNote],0);
scope_check([scope_change('workspace_meta',null,['key'=>'trip-row-order-1-2026-12-06'])],1);
scope_check([$international,scope_change('workspace_meta',null,['key'=>'carrier_vat_29'])],1);
scope_check([scope_change('workspace_meta',null,['key'=>'directory_deleted_record_22'])],1);
scope_check([scope_change('workspace_meta',null,['key'=>'table_layout_defaults_7'])],7);
scope_check([scope_change('user_view_preferences',null,['table_id'=>'7'])],7);
scope_check([scope_change('user_view_preferences',null,['table_id'=>'7']),
    scope_change('workspace_meta',null,['key'=>'grid_color_preset_3'])],7);
$privateCatalog=scope_change('catalog_entries',null,['catalog_id'=>'27']);
$privateCatalogOrder=scope_change('workspace_meta',null,['key'=>'directory_excel_order_27']);
scope_check([$privateCatalog,$privateCatalogOrder],0);
if (!workspace_undo_international_catalog_change($privateCatalog,1)
    || !workspace_undo_international_catalog_change($privateCatalogOrder,1)
    || workspace_undo_international_catalog_change($avtoNote,1)) {
    throw new RuntimeException('Unexpected catalog Undo audience');
}
scope_check([scope_change('catalog_entries',null,['catalog_id'=>'77'])],0);
scope_check([scope_change('workspace_meta',null,['key'=>'grid_color_preset_default'])],0);
scope_check([$international,scope_change('workspace_meta',null,['key'=>'grid_color_preset_default'])],0);
scope_check([scope_change('cell_versions',null,['record_id'=>'42'])],0);
scope_check([scope_change('records',['table_id'=>'1'],['table_id'=>'7'])],0);
foreach ([
    ['https://example.test/dltk-v3/vitrine?table=vyvoz&tripView=main','vyvoz'],
    ['https://example.test:443/dltk-v3/vitrine','vyvoz'],
    ['https://example.test/dltk-v3/vitrine?table=vyvoz&catalog=entries',null],
    ['https://example.test/dltk-v3/vitrine?table=vyvoz&quickCatalog=Z',null],
    ['https://example.test/dltk-v3/vitrine?table=international',null],
    ['https://example.test:444/dltk-v3/vitrine?table=vyvoz',null],
    ['https://other.test/dltk-v3/vitrine?table=vyvoz',null],
    ['https://example.test/other/vitrine?table=vyvoz',null],
    ['',null],
] as [$referer,$expected]) {
    if (workspace_undo_legacy_scope($referer,'https://example.test/dltk-v3','/dltk-v3/vitrine')!==$expected) {
        throw new RuntimeException('Unexpected legacy Undo scope');
    }
}
fwrite(STDOUT,"Undo scope checks passed.\n");
