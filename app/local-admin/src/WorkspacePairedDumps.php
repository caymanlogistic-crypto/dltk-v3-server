<?php
declare(strict_types=1);

// The backup worker names snapshots in UTC. The existing grid displays Moscow time.
function paired_dump_date(string $snapshot): ?DateTimeImmutable {
    if (!preg_match('/\A(\d{8}T\d{6}Z)-[a-f0-9]{8}\z/D',$snapshot,$match)) return null;
    $format='Ymd\THis\Z';
    $date=DateTimeImmutable::createFromFormat('!'.$format,$match[1],new DateTimeZone('UTC'));
    return $date && $date->format($format)===$match[1]
        ? $date->setTimezone(new DateTimeZone('Europe/Moscow')) : null;
}

function paired_dump_regular(string $path): ?array {
    $stat=@lstat($path);
    return $stat && ($stat['mode'] & 0170000)===0100000 && $stat['size']>0 && !is_link($path) ? $stat : null;
}

function paired_dump_metadata(string $file): ?array {
    $stat=paired_dump_regular($file);
    if (!$stat || $stat['size']>65536) return null;
    $json=@file_get_contents($file,false,null,0,65537);
    if ($json===false || strlen($json)!==$stat['size']) return null;
    $data=json_decode($json,true,16);
    return is_array($data) ? $data : null;
}

function paired_dump_expired(DateTimeImmutable $date,DateTimeImmutable $now): bool {
    return $date<=$now->sub(new DateInterval('PT24H')) || $date>$now;
}

function paired_dump_snapshot(string $root,string $snapshot,DateTimeImmutable $now): ?array {
    $date=paired_dump_date($snapshot);
    if (!$date || paired_dump_expired($date,$now)) return null;
    $folder=$root.'/'.$snapshot;
    if (is_link($folder) || !is_dir($folder)) return null;
    $verified=paired_dump_metadata($folder.'/verified.json');
    $manifest=paired_dump_metadata($folder.'/manifest.json');
    $path=$folder.'/lk.sql.gz';
    $stat=paired_dump_regular($path);
    $sha=$verified['sha256']??null;
    if (!$stat || !is_readable($path) || ($verified['isolated_restore']??null)!==true
        || ($verified['snapshot']??null)!==$snapshot || ($manifest['snapshot']??null)!==$snapshot
        || ($manifest['size']??null)!==$stat['size'] || !is_string($sha)
        || !preg_match('/\A[a-f0-9]{64}\z/D',$sha) || ($manifest['sha256']??null)!==$sha) return null;

    $config=runtime_config();
    $schemas=[$config['DB_NAME'],$config['ONEC_LIVE_SCHEMA']??''];
    if ($schemas[1]==='' || $schemas[0]===$schemas[1]) return null;
    foreach ([$manifest,$verified] as $report) {
        $inventory=$report['schemas']??null;
        if (!is_array($inventory) || count($inventory)!==2
            || !is_array($inventory[$schemas[0]]??null) || !is_array($inventory[$schemas[1]]??null)) {
            return null;
        }
    }
    foreach ($schemas as $schema) {
        $tables=$verified['schemas'][$schema]['tables']??null;
        if (!is_int($tables) || $tables<=0) return null;
    }
    return ['date'=>$date,'size'=>$stat['size'],'path'=>$path,'sha256'=>$sha,'inode'=>$stat['ino'],'device'=>$stat['dev']];
}

function paired_dump_files(string $root,DateTimeImmutable $now): array {
    $entries=@scandir($root,SCANDIR_SORT_DESCENDING);
    if ($entries===false) throw new ApiError('dump_storage','Хранилище резервных копий недоступно.',503);
    $files=[];
    foreach ($entries as $snapshot) {
        $file=paired_dump_snapshot($root,$snapshot,$now);
        if ($file!==null) $files['dltk-lk-1c-'.$snapshot.'.sql.gz']=$file;
    }
    return $files;
}

/** @return resource */
function paired_dump_open(string $root,string $name) {
    if (!preg_match('/\Adltk-lk-1c-(\d{8}T\d{6}Z-[a-f0-9]{8})\.sql\.gz\z/D',$name,$match)
        || !paired_dump_date($match[1])) {
        throw new ApiError('dump_not_found','Архив не найден.',404);
    }
    $file=paired_dump_snapshot($root,$match[1],database_dump_now());
    if (!$file) database_dump_unavailable('hourly');
    $stream=@fopen($file['path'],'rb');
    if ($stream===false) database_dump_unavailable('hourly');
    // Hash only the requested file. Rotation cannot switch the open handle underneath us.
    $stat=fstat($stream);
    $hash=hash_init('sha256');
    if (!$stat || $stat['dev']!==$file['device'] || $stat['ino']!==$file['inode']
        || $stat['size']!==$file['size'] || hash_update_stream($hash,$stream)!==$file['size']
        || !hash_equals($file['sha256'],hash_final($hash)) || !rewind($stream)
        || paired_dump_expired($file['date'],database_dump_now())) {
        fclose($stream);
        database_dump_unavailable('hourly');
    }
    return $stream;
}
