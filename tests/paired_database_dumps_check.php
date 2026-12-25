<?php
declare(strict_types=1);

require_once __DIR__.'/../app/local-admin/src/WorkspaceDatabaseDumps.php';

function runtime_config(): array {
    return ['DB_NAME'=>'lk_qa','ONEC_LIVE_SCHEMA'=>'onec_qa','PAIRED_BACKUP_DIR'=>$GLOBALS['root']];
}

function check_dump(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}

function sample_pair(DateTimeImmutable $date,string $suffix): string {
    $id=$date->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z').'-'.$suffix;
    $folder=$GLOBALS['root'].'/'.$id;
    mkdir($folder,0700);
    $bytes=gzencode("-- QA marker\n");
    $info=['snapshot'=>$id,'sha256'=>hash('sha256',$bytes),
        'schemas'=>['lk_qa'=>['tables'=>124],'onec_qa'=>['tables'=>9]]];
    file_put_contents($folder.'/lk.sql.gz',$bytes);
    file_put_contents($folder.'/manifest.json',json_encode($info+['size'=>strlen($bytes)]));
    file_put_contents($folder.'/verified.json',json_encode($info+['isolated_restore'=>true]));
    return $id;
}

$base=$argv[1]??sys_get_temp_dir();
if (PHP_OS_FAMILY==='Windows' && !preg_match('~^E:[/\\\\]~i',realpath($base)?:'')) {
    throw new RuntimeException('Укажите отдельную папку проверки на E:.');
}
$root=realpath($base).'/pairs-'.bin2hex(random_bytes(6));
if (!mkdir($root,0700)) throw new RuntimeException('Cannot initialize fixtures');
try {
    $now=new DateTimeImmutable('2026-12-25 01:15:00',new DateTimeZone('Europe/Moscow'));
    $first=sample_pair($now->modify('-1 hour'),'12345678');
    $last=sample_pair($now->modify('-24 hours +1 second'),'1234abcd');
    sample_pair($now->modify('-24 hours'),'12345679');
    sample_pair($now->modify('+1 second'),'12345670');
    $bad=sample_pair($now->modify('-12 hours'),'abcd1234');
    $proof=$root.'/'.$bad.'/verified.json';
    $receipt=json_decode(file_get_contents($proof),true);
    foreach (['isolated_restore'=>false,'snapshot'=>$first,'sha256'=>str_repeat('f',64),
        'schemas'=>['lk_qa'=>['tables'=>124]],'schemas_wrong'=>['lk_qa'=>['tables'=>124],'other'=>['tables'=>9]]] as $key=>$value) {
        $changed=$receipt;
        $changed[$key==='schemas_wrong' ? 'schemas' : $key]=$value;
        file_put_contents($proof,json_encode($changed));
        clearstatcache();
        check_dump(paired_dump_snapshot($root,$bad,$now)===null,'Invalid proof accepted: '.$key);
    }
    file_put_contents($proof,'{');
    clearstatcache();
    $files=paired_dump_files($root,$now);
    check_dump(array_keys($files)===['dltk-lk-1c-'.$first.'.sql.gz','dltk-lk-1c-'.$last.'.sql.gz'],'Order or 24h window');
    check_dump(reset($files)['date']->format('d.m.Y H:i:s')==='25.12.2026 00:15:00','UTC conversion');
    $next=paired_dump_files($root,$now->modify('+1 second'));
    check_dump(count($next)===2 && !isset($next['dltk-lk-1c-'.$last.'.sql.gz']),'Time window rollover');
    check_dump(!paired_dump_date('20260230T123456Z-abcdef01'),'Invalid calendar date');
    check_dump(!paired_dump_date('../'.$first),'Traversal');
    check_dump(database_dump_pair_root('daily')===null,'Daily group changed');
    check_dump(database_dump_pair_root('hourly')===realpath($root),'Pair directory ignored');
    if (PHP_OS_FAMILY!=='Windows') {
        $link=$root.'/20261224T221501Z-aaaaaaaa';
        symlink($root.'/'.$first,$link);
        check_dump(!paired_dump_snapshot($root,basename($link),$now),'Snapshot symlink');
        unlink($link);
    }
    $id=sample_pair(database_dump_now()->modify('-2 minutes'),'11112222');
    $handle=paired_dump_open($root,'dltk-lk-1c-'.$id.'.sql.gz');
    check_dump(gzdecode(stream_get_contents($handle))==="-- QA marker\n",'Incorrect stream');
    fclose($handle);
    echo "Paired archives OK\n";
} finally {
    foreach (scandir($root) as $entry) {
        if ($entry==='.' || $entry==='..') continue;
        $folder=$root.'/'.$entry;
        if (is_link($folder)) {unlink($folder);continue;}
        foreach (['manifest.json','verified.json','lk.sql.gz'] as $name) {
            if (is_file($folder.'/'.$name)) unlink($folder.'/'.$name);
        }
        rmdir($folder);
    }
    rmdir($root);
}
