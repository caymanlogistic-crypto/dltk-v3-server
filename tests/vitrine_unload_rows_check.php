<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceCatalogs.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceUnloadPoints.php';

// Rows can arrive out of order. An old K binding may coexist with a multi-stop trip.
$records=[
    ['id'=>40,'values_json'=>json_encode(['tripUnloadPoints'=>[
        ['pointId'=>81,'redirected'=>true],['pointId'=>91,'redirected'=>false],['pointId'=>81,'redirected'=>false],
    ]],JSON_THROW_ON_ERROR)],
    ['id'=>12,'values_json'=>'{}'],
    ['id'=>24,'values_json'=>'{"tripUnloadPoints":[{"pointId":77,"redirected":false}]}'],
    ['id'=>0,'values_json'=>'{}'],
];
$refs=[
    40=>['K'=>['id'=>90],'B'=>['id'=>10]],
    12=>['K'=>['id'=>82]],
    88=>['K'=>['id'=>55]],
];
$ids=workspace_trip_unload_point_ids($records,$refs);
sort($ids);
if ($ids!==[77,81,82,90,91]) {
    throw new RuntimeException('Unexpected selection across K bindings, multiple stops and unrelated rows');
}
// Empty batches must never fall back to a directory scan. No database is connected here.
if (workspace_trip_unload_point_ids([],$refs)!==[] ||
    workspace_trip_unload_batch(2,[],[],false)!==[[],[]]) {
    throw new RuntimeException('Empty rows and new drafts must skip catalog lookups');
}
$badSelections=array_map(static fn(mixed $id): array=>['pointId'=>$id,'redirected'=>false],
    ['81garbage','081',true,[81],81.3,'9223372036854775808',0,-1]);
$malformed=[['id'=>1,'values_json'=>json_encode(['tripUnloadPoints'=>$badSelections],JSON_THROW_ON_ERROR)]];
if (workspace_trip_unload_point_ids($malformed,[])!==[] ||
    workspace_trip_unload_view($badSelections,[81=>['id'=>81,'address'=>'wrong','color'=>null]],[],false)['details']!==[]) {
    throw new RuntimeException('Invalid point IDs must not bind to a different address');
}
$legacy=[['pointId'=>'81','redirected'=>false]];
if (workspace_trip_unload_point_ids([['id'=>1,'values_json'=>json_encode(['tripUnloadPoints'=>$legacy])]],[])!==[81] ||
    workspace_trip_unload_view($legacy,[81=>['id'=>81,'address'=>'old','color'=>null]],[],false)['value']!=='old') {
    throw new RuntimeException('A canonical numeric string must still resolve');
}
// Use a fake SQL boundary. Only one address read may supply both display and choices.
// Change the synthetic label on each read to detect a split view across two queries.
require_once __DIR__.'/../app/local-admin/src/WorkspaceDirectoryGrid.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceClientManagers.php';
$reviewReads=$addressReads=0;$reviewIds=[];
function wquery(string $sql,array $args=[]): object {
    global $reviewIds,$reviewReads,$addressReads,$addressSql;
    if (str_contains($sql,'SELECT value FROM workspace_meta')) {
        $key=$args[0];
        if ($key==='unload_points_review_2') $reviewReads++;
        $result=$key==='unload_points_review_2' ? $reviewIds : [];
        return new class($result) {
            public function __construct(private array $values) {}
            public function fetchColumn(): string {return json_encode($this->values,JSON_THROW_ON_ERROR);}
        };
    }
    if (!str_contains($sql,'unload_points p') || substr_count($sql,'?')!==count($args)) {
        throw new RuntimeException('Unexpected SQL or parameter count');
    }
    $addressSql=$sql;
    return new class(++$addressReads) {
        public function __construct(private int $read) {}
        public function fetchAll(): array {
            $point=['id'=>81,'active'=>1,'client_id'=>18,'client'=>'Client','address'=>'Address '.$this->read,'color'=>null];
            return [$point,array_replace($point,['id'=>83,'client_id'=>19,'address'=>'Other'])];
        }
    };
}
if (workspace_trip_unload_client_ids([['id'=>5],['id'=>7]],[5=>['B'=>['id'=>18]],7=>['B'=>['id'=>18]]])!==[18] ||
    workspace_trip_unload_client_ids([['id'=>7]],[])!==null || workspace_trip_unload_client_ids([],[])!==[]) {
    throw new RuntimeException('Client references and legacy names must select the correct scope');
}
foreach ([[81],[]] as $flags) {
    $reviewIds=$flags;$reviewReads=$addressReads=0;
    [$selected,$options]=workspace_trip_unload_batch(2,[81,83],[18],true);
    if (($selected[81]['address']??null)!=='Address 1' || !isset($selected[83]) || $reviewReads!==1 || $addressReads!==1 ||
        $options!==($flags ? [] : ['id:18'=>['Address 1']])) {
        throw new RuntimeException('Read addresses and review flags once per batch and refresh on the next request');
    }
    $complete=workspace_unload_points(2,18);
    if ($complete[81]['review_required']!==(bool)$flags) throw new RuntimeException('Directory review flag lost');
}
$reviewReads=$addressReads=0;
[$selected,$options]=workspace_trip_unload_batch(2,[81],[],false);
if (array_keys($selected)!==[81] || $options || $reviewReads!==0 || $addressReads!==1) {
    throw new RuntimeException('No editor access must skip choice metadata');
}
[$selected,$options]=workspace_trip_unload_batch(2,[],null,false);
if ($selected || array_keys($options)!==['id:18','id:19']) throw new RuntimeException('Full editor choices missing');
// A blank draft and a legacy row can share a page with bound rows. The broad fallback
// is internal: only the keys resolved for this page may reach the returned options.
$mixedRecords=[['id'=>5],['id'=>7],['id'=>0]];
$mixedRefs=[5=>['B'=>['id'=>18]]];
if (workspace_trip_unload_client_ids($mixedRecords,$mixedRefs)!==null) throw new RuntimeException('Missing B fallback');
[$selected,$options]=workspace_trip_unload_batch(2,[81],null,false);
$keys=[workspace_unload_client_key(18,'Client')=>true,workspace_unload_client_key(null,' Legacy ')=>true,
    workspace_unload_client_key(null,'')=>true];
if (array_keys(array_intersect_key($options,$keys))!==['id:18'] || count($selected)!==1 ||
    str_contains($addressSql,'unload_point_contacts') || str_contains($addressSql,'contact.')) {
    throw new RuntimeException('Blank B and hidden L must not return unrelated choices or fetch contacts');
}
$display=workspace_trip_unload_view([['pointId'=>81,'redirected'=>true]],$selected,[],false);
if ($display['contact']!=='' || !$display['redirected'] || $display['pointId']!==81) {
    throw new RuntimeException('A K-only projection must keep the original point and omit contact text');
}
echo "Vitrine unload row selection OK\n";
