<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripRowOrder.php';

function projection_check(mixed $actual,mixed $expected,string $scenario): void {
    if ($actual!==$expected) throw new RuntimeException($scenario);
}

projection_check(workspace_undo_broadcast_rows(range(10,509)),['rowIds'=>range(10,509)],'Legacy 500-row payload');
projection_check(workspace_undo_broadcast_rows(range(510,10)),['rowIdRanges'=>[[10,510]]],'501 consecutive rows');
$mixed=[...range(10,309),...range(400,601),900];
projection_check(workspace_undo_broadcast_rows(array_reverse($mixed)),['rowIdRanges'=>[[10,309],[400,601],[900,900]]],
    'Range projection keeps sparse gaps and distinct endpoints');
projection_check(workspace_undo_broadcast_rows(range(2,12002,2)),[],'An oversized sparse packet uses the fallback');

$source='2026-12-03';
$destination='2026-12-04';
$fromBefore=['before'=>[[1,10000]],'next'=>1];
$fromAfter=['before'=>[[0,10000]],'next'=>1];
$ranks=[$source=>workspace_trip_encode_slots([11,-10000,12],1,10001)];
$groups=['before'=>[$source=>[11,12],$destination=>[13]],'after'=>[$source=>[12],$destination=>[13,11]],
    'slots'=>[$source=>$fromAfter]];
$order=workspace_trip_reorder_event_projection($source,$destination,true,$groups,$ranks,$destination);
$digest=hash('sha256',wjson([$source,$destination,[11,12],[13],[12],[13,11],[$fromBefore,null],[$fromAfter,null]]));
projection_check($order,['today'=>$destination,'after'=>true,'slots'=>[$fromAfter,null],'signature'=>$digest],
    'Cross-day projection omits trip dates and row arrays');

$groups=['before'=>[$source=>[11,12]],'after'=>[$source=>[12,11]],'slots'=>[]];
$order=workspace_trip_reorder_event_projection($source,$source,true,$groups,[],$destination);
$digest=hash('sha256',wjson([$source,$source,[11,12],null,[12,11],null,[null,null],[null,null]]));
projection_check($order,['today'=>$destination,'after'=>true,'slots'=>[null,null],'signature'=>$digest],
    'Same-day projection uses one group');
$groups['before'][$source]=range(1,513);
projection_check(workspace_trip_reorder_event_projection($source,$source,true,$groups,[],$destination),null,
    'Large distant groups use the manifest fallback');

projection_check(workspace_undo_compact_trip_rank(['value'=>'[4,12,8]']),[4,12,8],'Plain rank supports compensation');
projection_check(workspace_undo_compact_trip_rank(['value'=>'["day-slots-v1:1",4,-10000]']),null,
    'A reserved slot remains on exact snapshot replay');
projection_check(workspace_undo_trip_target_position([50,51,60,61],[],50,51,1,false),1,
    'Undo removes only the owned row at the target');
projection_check(workspace_undo_trip_target_position([50,99,51,60],[],50,51,1,false),null,
    'A new occupant of the same target gap prevents undo');
projection_check(workspace_undo_trip_target_position([50,70,80],[50,60,70],50,51,1,true),1,
    'Redo can use the next surviving expected neighbor');
projection_check(workspace_undo_trip_target_position([50,99,70],[50,60,70],50,51,1,true),null,
    'A new occupant of the same target gap prevents redo');
projection_check(workspace_undo_trip_target_position([49,51,50,60],[],50,51,-1,false),1,
    'Undo can remove a row before an unchanged target');
projection_check(workspace_undo_trip_origin_position([99,40],[70],70,[99=>-1,40=>1]),1,
    'Use the captured order of earlier peers even with non-monotonic row numbers');
projection_check(workspace_undo_trip_origin_position([40,99],[70],70,[99=>-1,40=>1]),null,
    'Crossing position constraints are not silently reordered');
projection_check(workspace_undo_trip_origin_position([99,40],[70],70,[]),null,
    'An unknown shared position cannot be reconstructed');

$original=[84,12,86,14,88,16,90,18,92,20,94,22];
$anchors=array_combine($original,range(100,111));
$basis=$redoBasis=[];
$origin=$original;
$target=[];
foreach ($anchors as $trip=>$anchor) {
    $basis[$trip]=$origin;
    $origin=array_values(array_diff($origin,[$trip]));
    array_push($target,$anchor,$trip);
}
$undoOrder=[90,22,12,94,20,86,14,92,16,18,84,88];
foreach ($undoOrder as $trip) {
    $position=workspace_undo_trip_target_position($target,[],$anchors[$trip],$trip,1,false);
    if ($position===null) throw new RuntimeException('Each independent destination can be undone');
    array_splice($target,$position,1);
    $redoBasis[$trip]=$target;
    $sides=[];
    foreach ($origin as $peer) $sides[$peer]=array_search($peer,$original,true)<=>array_search($trip,$original,true);
    $position=workspace_undo_trip_origin_position($origin,$basis[$trip],$trip,$sides);
    if ($position===null) throw new RuntimeException('Each independent origin position is recoverable');
    array_splice($origin,$position,0,[$trip]);
}
projection_check($origin,$original,'Twelve independent undos restore the exact original order');
projection_check($target,array_values($anchors),'All foreign destination rows keep their order');
foreach (array_reverse($undoOrder) as $trip) {
    $position=workspace_undo_trip_target_position($target,$redoBasis[$trip],$anchors[$trip],$trip,1,true);
    if ($position===null) throw new RuntimeException('Each independent target can be redone');
    array_splice($target,$position,0,[$trip]);
}
$expected=[];
foreach ($anchors as $trip=>$anchor) array_push($expected,$anchor,$trip);
projection_check($target,$expected,'Twelve redos return each trip to its own destination');

echo "Realtime projections passed\n";
