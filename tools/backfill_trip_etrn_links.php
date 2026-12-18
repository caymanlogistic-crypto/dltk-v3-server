<?php
declare(strict_types=1);

$actorId=filter_var($argv[1]??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
$mode=$argv[2]??'--report';
if (PHP_SAPI!=='cli' || !$actorId || !in_array($mode,['--report','--apply'],true) || count($argv)>3) {
    fwrite(STDERR,"Usage: php tools/backfill_trip_etrn_links.php <superadmin-user-id> [--report|--apply]\n");
    exit(2);
}

require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/Vitrine.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceTripEtrn.php';

$actor=workspace_user($actorId);
if (!$actor) throw new RuntimeException('Указанная учётная запись не найдена.');
$_SESSION=['user_id'=>$actorId,'auth_version'=>$actor['auth_version']];
if (!in_array('superadmin',workspace_current_role_codes(),true)) throw new RuntimeException('Нужен действующий суперадминистратор.');
$table=workspace_table('vyvoz');
workspace_trip_etrn_require($table);
$identity=workspace_trip_etrn_identity();
if ($identity['demo'] || !workspace_trip_etrn_uuid($identity['box'])) {
    throw new RuntimeException('Для сверки нужен настроенный ящик с локальным зеркалом Контур.Логистики.');
}

$db=workspace_db();
$db->exec('START TRANSACTION READ ONLY');
$report=['trips'=>0,'existing'=>0,'matched'=>0,'unresolved'=>0,'ambiguous'=>0,'written'=>0,'changed'=>0];
$plan=$owners=$uids=[];
$directoryCache=[];
$after=0;
while ($records=wquery('SELECT * FROM records WHERE table_id=? AND archived=0 AND id>? ORDER BY id LIMIT 250',
    [$table['id'],$after])->fetchAll()) {
    $candidates=workspace_trip_etrn_mirror_candidates($records);
    foreach ($records as $record) {
        $after=$id=(int)$record['id'];
        $trip=json_decode($record['values_json'],true,flags:JSON_THROW_ON_ERROR);
        if (trim(workspace_string($trip['H']??''))==='') continue;
        $report['trips']++;
        if (workspace_trip_etrn_document($id)) {
            $report['existing']++;
            continue;
        }
        $match=workspace_trip_etrn_historical_link($table,$record,$candidates,$directoryCache);
        if (!$match) {
            $report['unresolved']++;
            continue;
        }
        $owners[$match['transportation_id']][]=$id;
        if (workspace_trip_etrn_uuid($match['etrn_uid'])) $uids[$match['etrn_uid']][]=$id;
        $plan[$id]=[$match['transportation_id'],$match['title_id'],$match['etrn_uid']];
    }
}
$db->rollBack();
foreach ([...array_values($owners),...array_values($uids)] as $ids) {
    if (count($ids)<2) continue;
    foreach ($ids as $id) {
        if (!isset($plan[$id])) continue;
        unset($plan[$id]);
        $report['ambiguous']++;
    }
}
$report['matched']=count($plan);

if ($mode==='--apply') {
    $db->exec('SET SESSION innodb_lock_wait_timeout=5');
    foreach ($plan as $id=>$signature) {
        try {
            $written=workspace_transaction(static function() use($id,$signature,$table,$actorId): bool {
                $record=wquery('SELECT * FROM records WHERE table_id=? AND id=? AND archived=0 FOR UPDATE',
                    [$table['id'],$id])->fetch();
                if (!$record || workspace_trip_etrn_document($id)) return false;
                $match=workspace_trip_etrn_historical_link($table,$record,workspace_trip_etrn_mirror_candidates([$record]));
                if (!$match || [$match['transportation_id'],$match['title_id'],$match['etrn_uid']]!==$signature) return false;
                $snapshot=$match['mirror'];
                foreach ($snapshot['titles'] as &$title) unset($title['href']);
                unset($title);
                wquery("INSERT INTO trip_etrn_drafts
                    (record_id,operation_id,box_id,document_id,title_id,transportation_id,etrn_uid,phase,fields,provider_snapshot,actor_id)
                    VALUES (?,?,?,?,?,?,?,'external','{}',?,?)",
                    [$id,workspace_trip_etrn_operation_id(),$match['box_id'],$match['document_id'],$match['title_id'],
                        $match['transportation_id'],workspace_trip_etrn_uuid($match['etrn_uid']) ? $match['etrn_uid'] : null,
                        wjson($snapshot),$actorId]);
                workspace_audit(['tableId'=>$table['id'],'recordId'=>$id,'row'=>$record['row_num'],'column'=>'DY',
                    'label'=>'ЭТрН из Контур.Логистики','category'=>'trip_etrn','action'=>'historical_link',
                    'after'=>workspace_trip_etrn_status($snapshot)['label']]);
                return true;
            });
        } catch (PDOException $error) {
            if (($error->errorInfo[1]??null)!==1062) throw $error;
            $written=false;
        }
        $report[$written ? 'written' : 'changed']++;
    }
}

echo wjson($report),PHP_EOL;

function workspace_trip_etrn_historical_link(array $table,array $record,array $candidates,?array &$directoryCache=null): ?array {
    $doc=workspace_trip_etrn_existing($table,$record,$candidates,directoryCache:$directoryCache);
    if (!$doc) return null;
    if (workspace_trip_etrn_uuid($doc['etrn_uid']) && wquery('SELECT 1 FROM trip_etrn_drafts WHERE box_id=? AND etrn_uid=? LIMIT 1',
        [$doc['box_id'],$doc['etrn_uid']])->fetchColumn()) return null;
    foreach ($doc['mirror']['titles']??[] as $title) {
        if ($title['id']===$doc['title_id'] && $title['title']==='Т1' && $title['status']==='sent') return $doc;
    }
    return null;
}
