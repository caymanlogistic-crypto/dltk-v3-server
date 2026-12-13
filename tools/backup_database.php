<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') exit(1);
require_once __DIR__.'/../app/local-admin/src/bootstrap.php';
require_once __DIR__.'/../app/local-admin/src/Workspace.php';
require_once __DIR__.'/../app/local-admin/src/WorkspaceDatabaseDumps.php';

function database_dump_prepare_directories(): void {
    foreach ([null,...array_keys(DATABASE_DUMP_GROUPS)] as $group) {
        $directory=database_dump_directory($group);
        if (is_link($directory) || (!is_dir($directory) && !mkdir($directory,0700))) {
            throw new RuntimeException('Каталог резервных копий недоступен.');
        }
    }
}

function database_dump_mysqldump(string $archive): void {
    $config=runtime_config();
    $credentials=getenv('DLTK_DB_DUMP_CNF');
    if (!$credentials || !is_readable($credentials)) {
        throw new RuntimeException('Настройте закрытый файл доступа для резервного копирования.');
    }
    $endpoint=empty($config['DB_SOCKET'])
        ? ['--protocol=TCP','--host='.$config['DB_HOST'],'--port='.$config['DB_PORT']]
        : ['--protocol=SOCKET','--socket='.$config['DB_SOCKET']];
    $command=[PHP_OS_FAMILY==='Windows' ? 'mysqldump.exe' : '/usr/bin/mysqldump',
        '--defaults-file='.$credentials,'--no-login-paths',...$endpoint,'--single-transaction','--quick',
        '--skip-lock-tables','--skip-add-locks','--no-tablespaces','--set-gtid-purged=OFF','--hex-blob',
        '--default-character-set=utf8mb4','--triggers',$config['DB_NAME']];
    $null=PHP_OS_FAMILY==='Windows' ? 'NUL' : '/dev/null';
    // Windows anonymous pipes can stall on a large result. Redirect to a private file there.
    $raw=PHP_OS_FAMILY==='Windows' ? $archive.'.raw' : null;
    $output=$raw===null ? ['pipe','w'] : ['file',$raw,'wb'];
    $process=proc_open($command,[0=>['file',$null,'r'],1=>$output,2=>['file',$null,'w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Не удалось запустить mysqldump.');
    $stream=$pipes[1]??null;
    try {
        if ($raw!==null) {
            $exit=proc_close($process);
            $process=null;
            if ($exit!==0) throw new RuntimeException('mysqldump завершился с ошибкой. Проверьте доступ и состояние MySQL.');
            $stream=fopen($raw,'rb');
            if ($stream===false) throw new RuntimeException('Не удалось прочитать вывод mysqldump.');
        }
        database_dump_compress($stream,$archive);
        fclose($stream);
        $stream=null;
        if ($process!==null) {
            $exit=proc_close($process);
            $process=null;
            if ($exit!==0) throw new RuntimeException('mysqldump завершился с ошибкой. Проверьте доступ и состояние MySQL.');
        }
    } finally {
        if (is_resource($stream)) fclose($stream);
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
        if ($raw!==null && is_file($raw)) unlink($raw);
    }
}

function database_dump_compress($stream,string $archive): void {
    $compressed=gzopen($archive,'wb6');
    if ($compressed===false) throw new RuntimeException('Не удалось открыть сжатый архив.');
    $size=0;
    try {
        while (!feof($stream)) {
            $chunk=fread($stream,262144);
            if ($chunk===false || ($chunk!=='' && gzwrite($compressed,$chunk)!==strlen($chunk))) {
                throw new RuntimeException('Не удалось записать сжатый архив.');
            }
            $size+=strlen($chunk);
        }
    } finally {
        $closed=gzclose($compressed);
    }
    if (!$closed || $size===0) throw new RuntimeException('Дамп MySQL оказался пустым или не записался.');
}

function database_dump_archive(DateTimeImmutable $now): string {
    $hourly=database_dump_directory('hourly');
    $pending=glob($hourly.'/.dltk-db-*.sql.gz.pending',GLOB_NOSORT) ?: [];
    $raw=glob($hourly.'/.dltk-db-*.sql.gz.pending.raw',GLOB_NOSORT) ?: [];
    foreach ([...$pending,...$raw] as $stale) {
        if (is_file($stale) && !is_link($stale) && !unlink($stale)) {
            throw new RuntimeException('Не удалось удалить незавершённый временный файл.');
        }
    }
    $name='dltk-db-'.$now->format('Ymd\THis').'-'.bin2hex(random_bytes(6)).'.sql.gz';
    $temporary=$hourly.'/.'.$name.'.pending';
    try {
        database_dump_mysqldump($temporary);
        if (!rename($temporary,$hourly.'/'.$name)) {
            throw new RuntimeException('Не удалось сохранить почасовой архив.');
        }
    } finally {
        if (is_file($temporary)) unlink($temporary);
    }
    $daily=database_dump_directory('daily').'/dltk-db-'.$now->format('Y-m-d').'.sql.gz';
    $firstOfDay=$name;
    foreach (database_dump_files('hourly') as $hour=>$file) {
        if ($file['date']->format('Y-m-d')===$now->format('Y-m-d')) $firstOfDay=$hour;
    }
    if (is_link($daily) || (!is_file($daily) && !link($hourly.'/'.$firstOfDay,$daily))) {
        throw new RuntimeException('Не удалось сохранить дневной архив.');
    }
    return $name;
}

function database_dump_prune(DateTimeImmutable $now): void {
    foreach (DATABASE_DUMP_GROUPS as $group=>$label) {
        $cutoff=database_dump_cutoff($group,$now);
        foreach (database_dump_files($group) as $name=>$file) {
            if ($file['date']<$cutoff && !unlink(database_dump_directory($group).'/'.$name)) {
                throw new RuntimeException('Не удалось удалить просроченный архив.');
            }
        }
    }
}

function database_dump_claim(): ?int {
    $db=workspace_db();
    $db->beginTransaction();
    try {
        $schedule=crone_schedule(CRONE_DATABASE_DUMP_JOB,true);
        $manual=$schedule['requested_by']!==null;
        if (!$manual && (!$schedule['enabled'] || !$schedule['due'])) {
            $db->commit();
            return null;
        }
        if ($schedule['last_run_id']!==null) {
            wquery("UPDATE integration_connection_journal SET outcome='interrupted' WHERE id=? AND outcome='running'",
                [(int)$schedule['last_run_id']]);
        }
        $source='CRONE · '.CRONE_DATABASE_DUMP_TITLE.' · '.($manual ? 'Ручной запуск' : 'По расписанию');
        $id=integration_connection_journal_add((int)$schedule['requested_by'],$schedule['requested_name']??'Система',
            $source,'running',0,['provider'=>INTEGRATION_DATABASE_DUMPS_PROVIDER,'operation'=>'backup'],[]);
        wquery('UPDATE crone_job_schedules SET last_run_id=?,
            next_run_at=IF(enabled=1 AND next_run_at<=UTC_TIMESTAMP(6),
                TIMESTAMPADD(MINUTE,interval_minutes,UTC_TIMESTAMP()),next_run_at),
            requested_by=NULL,requested_name=NULL WHERE job_key=?',[$id,CRONE_DATABASE_DUMP_JOB]);
        $db->commit();
        return $id;
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}

function database_dump_run(): string {
    $lock='dltk.db-dump.'.runtime_config()['DB_NAME'];
    $lock=substr($lock,0,24).'.'.substr(hash('sha256',$lock),0,32);
    if ((int)wquery('SELECT GET_LOCK(?,0)',[$lock])->fetchColumn()!==1) return 'busy';
    try {
        $id=database_dump_claim();
        if ($id===null) return 'idle';
        $started=hrtime(true);
        $outcome='ok';
        $checks=[];
        try {
            $now=database_dump_now();
            database_dump_prepare_directories();
            database_dump_prune($now);
            $name=database_dump_archive($now);
            wquery('UPDATE crone_job_schedules SET last_success_at=UTC_TIMESTAMP(6) WHERE job_key=?',[CRONE_DATABASE_DUMP_JOB]);
            $checks=[['resource'=>$name,'outcome'=>'ok']];
        } catch (Throwable $error) {
            $outcome='storage';
            $checks[]=['resource'=>get_class($error)===RuntimeException::class ? $error->getMessage() : 'Ошибка резервного копирования',
                'outcome'=>$outcome];
        }
        wquery('UPDATE integration_connection_journal SET outcome=?,duration_ms=?,checks_json=? WHERE id=?',
            [$outcome,(int)((hrtime(true)-$started)/1000000),wjson($checks),$id]);
        return $outcome;
    } finally {
        wquery('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}

umask(0077);
try {
    $result=database_dump_run();
    fwrite(STDOUT,$result.PHP_EOL);
    exit(in_array($result,['idle','busy','ok'],true) ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR,"Не удалось проверить задание резервного копирования.\n");
    exit(1);
}
