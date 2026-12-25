<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceCrone.php';
require_once __DIR__.'/WorkspacePairedDumps.php';

const DATABASE_DUMP_STORAGE = 'database-dumps';
const DATABASE_DUMP_GROUPS = ['hourly'=>'Почасовые копии', 'daily'=>'Дневные копии'];

function database_dump_now(): DateTimeImmutable {
    return new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
}

function database_dump_resolve_storage(string $configured): string {
    $path=str_replace('\\','/',$configured);
    $absolute=PHP_OS_FAMILY==='Windows' ? preg_match('~^[A-Za-z]:/~',$path) : str_starts_with($path,'/');
    $resolved=$absolute && !is_link($path) && is_dir($path) ? realpath($path) : false;
    $public=realpath(__DIR__.'/../public');
    if ($resolved===false || $public===false) {
        throw new ApiError('dump_storage','Хранилище резервных копий недоступно.',503);
    }
    $canonical=static fn(string $directory): string=>rtrim(str_replace('\\','/',$directory),'/').'/';
    $target=$canonical($resolved);
    $webRoot=$canonical($public);
    if (PHP_OS_FAMILY==='Windows') {
        $target=strtolower($target);
        $webRoot=strtolower($webRoot);
    }
    if (str_starts_with($target,$webRoot)) {
        throw new ApiError('dump_storage','Хранилище резервных копий недоступно.',503);
    }
    return $resolved;
}

function database_dump_directory(?string $group=null): string {
    $root=private_dir().'/'.DATABASE_DUMP_STORAGE;
    return $group===null ? $root : $root.'/'.$group;
}

// The standalone backup job must only see and prune its own files.
function database_dump_pair_root(string $group): ?string {
    $path=trim(runtime_config()['PAIRED_BACKUP_DIR']??'');
    return $group==='hourly' && $path!=='' ? database_dump_resolve_storage($path) : null;
}

function database_dump_date(string $group,string $name): ?DateTimeImmutable {
    if ($group==='hourly' && preg_match('/\Adltk-db-(\d{8}T\d{6})-[a-f0-9]{12}\.sql\.gz\z/D',$name,$match)) {
        $format='Ymd\THis';
    } elseif ($group==='daily' && preg_match('/\Adltk-db-(\d{4}-\d{2}-\d{2})\.sql\.gz\z/D',$name,$match)) {
        $format='Y-m-d';
    } else {
        return null;
    }
    $date=DateTimeImmutable::createFromFormat('!'.$format,$match[1],new DateTimeZone('Europe/Moscow'));
    return $date && $date->format($format)===$match[1] ? $date : null;
}

function database_dump_cutoff(string $group,DateTimeImmutable $now): DateTimeImmutable {
    if ($group==='hourly') return $now->sub(new DateInterval('P4D'));
    $month=$now->modify('first day of this month')->modify('-3 months');
    return $month->setDate((int)$month->format('Y'),(int)$month->format('m'),
        min((int)$now->format('j'),(int)$month->format('t')))->setTime(0,0);
}

function database_dump_files(string $group): array {
    $root=database_dump_directory();
    $directory=database_dump_directory($group);
    if (is_link($root) || is_link($directory)) {
        throw new ApiError('dump_storage','Хранилище резервных копий недоступно.',503);
    }
    if (!file_exists($directory)) return [];
    $entries=@scandir($directory,SCANDIR_SORT_DESCENDING);
    if ($entries===false) throw new ApiError('dump_storage','Хранилище резервных копий недоступно.',503);
    $files=[];
    foreach ($entries as $name) {
        $date=database_dump_date($group,$name);
        if ($date===null) continue;
        $path=$directory.'/'.$name;
        $stat=@lstat($path);
        if ($stat && ($stat['mode'] & 0170000)===0100000 && $stat['size']>0) {
            $files[$name]=['date'=>$date,'size'=>$stat['size']];
        }
    }
    return $files;
}

function database_dump_group(): string {
    $group=$_GET['group']??null;
    return $group==='daily' ? 'daily' : 'hourly';
}

function database_dump_grid_model(): array {
    crone_require_admin();
    $group=database_dump_group();
    $key='database-dumps-'.$group;
    return [
        'id'=>0,'directoryKey'=>$key,'slug'=>'catalog-'.$key,'title'=>'Дамп БД','personalLayoutForAdmin'=>true,
        'columns'=>[
            ['letter'=>'A','label'=>$group==='daily' ? 'Дата, МСК' : 'Дата и время, МСК'],
            ['letter'=>'B','label'=>'Размер','alignRight'=>true],
            ['letter'=>'C','label'=>'Архив','kind'=>'database-dump-download','filter'=>false,'copy'=>false,'export'=>false],
        ],
    ];
}

function database_dump_grid_data(?array $requestedRows,bool $complete,bool $ignoreToolbar): array {
    $model=database_dump_grid_model();
    $group=database_dump_group();
    $now=database_dump_now();
    $paired=database_dump_pair_root($group);
    $files=$paired===null ? database_dump_files($group) : paired_dump_files($paired,$now);
    $cutoff=$paired===null ? database_dump_cutoff($group,$now) : null;
    $search=!$ignoreToolbar && is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,160) : '';
    $requested=$requestedRows===null ? null : array_fill_keys($requestedRows,true);
    $rows=$rowIds=[];
    foreach ($files as $name=>$file) {
        if ($cutoff!==null && $file['date']<$cutoff) continue;
        $date=$file['date']->format($group==='daily' ? 'd.m.Y' : 'd.m.Y H:i:s');
        $size=$file['size']>=1048576
            ? number_format($file['size']/1048576,1,',',' ').' МБ'
            : number_format($file['size']/1024,1,',',' ').' КБ';
        if ($search!=='' && mb_stripos($date.' '.$size.' '.$name,$search)===false) continue;
        // The name remains unique when newer files are added or old ones rotate out of the list.
        $id=(int)hexdec(substr(hash('sha256',$name),0,13))+1;
        $rowIds[]=$id;
        if (!$complete && ($requested===null ? count($rows)>=100 : !isset($requested[$id]))) continue;
        $rows[]=[
            'rowIndex'=>$id,'rowLabel'=>count($rowIds),'values'=>['A'=>$date,'B'=>$size,'C'=>'Скачать'],
            'dumpDownload'=>'/system/database-dumps/download?'.http_build_query(['group'=>$group,'file'=>$name]),
        ];
    }
    return ['table'=>$model,'columns'=>$model['columns'],'rows'=>$rows,'rowIds'=>$rowIds,'palette'=>[],
        'catalogGrid'=>['archive'=>false,'canEdit'=>false,'search'=>$search,'dumpGroup'=>$group]];
}

function database_dump_unavailable(string $group): never {
    header('Location: '.app_url_path('/system/database-dumps?'.http_build_query(['group'=>$group,'unavailable'=>'1'])),true,303);
    exit;
}

/** @return resource */
function database_dump_legacy_open(string $group,string $name) {
    $date=database_dump_date($group,$name);
    if ($date===null) {
        throw new ApiError('dump_not_found','Архив не найден.',404);
    }
    if ($date<database_dump_cutoff($group,database_dump_now())) database_dump_unavailable($group);
    $path=database_dump_directory($group).'/'.$name;
    if (is_link(database_dump_directory()) || is_link(database_dump_directory($group)) || is_link($path) || !is_file($path)) {
        database_dump_unavailable($group);
    }
    $stream=@fopen($path,'rb');
    if ($stream===false) database_dump_unavailable($group);
    return $stream;
}

function database_dump_download(): never {
    $group=$_GET['group']??null;
    $name=$_GET['file']??null;
    if (!is_string($group) || !isset(DATABASE_DUMP_GROUPS[$group]) || !is_string($name)) {
        throw new ApiError('dump_not_found','Архив не найден.',404);
    }
    $paired=database_dump_pair_root($group);
    $stream=$paired===null ? database_dump_legacy_open($group,$name) : paired_dump_open($paired,$name);
    try {
        $actor=workspace_current_user();
        integration_connection_journal_add((int)$actor['id'],$actor['name'],'Дамп БД · Скачивание','ok',0,
            ['provider'=>INTEGRATION_DATABASE_DUMPS_PROVIDER,'operation'=>'download','group'=>$group,'file'=>$name],[]);
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/gzip');
        header('Content-Disposition: attachment; filename="'.$name.'"');
        header('Content-Length: '.fstat($stream)['size']);
        fpassthru($stream);
    } finally {
        fclose($stream);
    }
    exit;
}

function database_dump_route(string $path): void {
    crone_require_admin();
    if (($_SERVER['REQUEST_METHOD']??'')!=='GET') {
        header('Allow: GET');
        throw new ApiError('method_not_allowed','Доступен только просмотр.',405);
    }
    if ($path==='/system/database-dumps/download') database_dump_download();
    require_once __DIR__.'/Vitrine.php';
    render_vitrine(onecView:'database-dumps');
}
