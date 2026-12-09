<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceCrone.php';

function kontur_data_route(string $path): void {
    crone_require_admin();
    if (($_SERVER['REQUEST_METHOD']??null)!=='GET') {
        throw new ApiError('method_not_allowed','Доступен только просмотр.',405);
    }
    if ($path==='/kontur-data') {
        require_once __DIR__.'/Vitrine.php';
        $_GET['catalog']='kontur-data';
        render_vitrine();
        return;
    }
    $box=kontur_data_box();
    if ($path==='/kontur-data/organization') {
        $json=$box===null ? false : wquery('SELECT payload FROM kontur_logistics_organizations WHERE box_id=?',[$box])->fetchColumn();
        $filename='kontur-organization.json';
    } else {
        $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $row=$box===null || $id===false ? false : wquery(
            'SELECT summary, detail, transportation_id, archive_present, source_modified FROM kontur_logistics_transportations
            WHERE box_id=? AND id=?',[$box,$id])->fetch();
        if ($path==='/kontur-data/archive') {
            if (!$row || $row['archive_present']!==$row['source_modified']) throw new ApiError('not_found','Архив ЭТрН не найден.',404);
            $file=integration_kontur_archive_path($box,$row['transportation_id'],$row['archive_present']);
            $stream=@fopen($file,'rb');
            if ($stream===false) throw new ApiError('not_found','Архив ЭТрН не найден.',404);
            header('Cache-Control: no-store');
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="kontur-etrn-'.$id.'.zip"');
            fpassthru($stream);
            fclose($stream);
            return;
        }
        $json=$row ? json_encode([
            'summary'=>json_decode($row['summary'],true,64,JSON_THROW_ON_ERROR),
            'detail'=>$row['detail']===null ? null : json_decode($row['detail'],true,64,JSON_THROW_ON_ERROR),
            'events'=>array_map(static fn(string $event): array=>json_decode($event,true,64,JSON_THROW_ON_ERROR),
                wquery('SELECT payload FROM kontur_logistics_events WHERE box_id=? AND transportation_id=?
                    ORDER BY happened_at,event_key',[$box,$row['transportation_id']])->fetchAll(PDO::FETCH_COLUMN)),
        ],JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) : false;
        $filename='kontur-etrn-'.$id.'.json';
    }
    if ($json===false) throw new ApiError('not_found','Сохранённые данные не найдены.',404);
    header('Cache-Control: no-store');
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    echo $json;
}

function kontur_data_box(): ?string {
    $id=wquery('SELECT box_id FROM kontur_logistics_organizations ORDER BY synced_through DESC LIMIT 1')->fetchColumn();
    return is_string($id) ? $id : null;
}

function kontur_data_grid_model(): array {
    crone_require_admin();
    return [
        'id'=>0,'directoryKey'=>'kontur-data','slug'=>'catalog-kontur-data','title'=>INTEGRATION_KONTUR_TITLE,
        'personalLayoutForAdmin'=>true,
        'columns'=>[
            ['letter'=>'A','label'=>'Номер ЭТрН'],
            ['letter'=>'B','label'=>'Дата ЭТрН'],
            ['letter'=>'C','label'=>'Статус ЭТрН'],
            ['letter'=>'D','label'=>'Участники перевозки'],
            ['letter'=>'E','label'=>'Изменено в Контур.Логистике, МСК'],
            ['letter'=>'F','label'=>'ID перевозки'],
        ],
    ];
}

function kontur_data_grid_data(?array $requestedRows,bool $complete,bool $ignoreToolbar): array {
    $model=kontur_data_grid_model();
    $box=kontur_data_box();
    $search=!$ignoreToolbar && is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,160) : '';
    $rowIds=[];
    if ($box!==null) {
        $sql='SELECT id FROM kontur_logistics_transportations WHERE box_id=?';
        $parameters=[$box];
        if ($search!=='') {
            $sql.=' AND (INSTR(CONVERT(transportation_id USING utf8mb4),?)>0 OR INSTR(
                CAST(summary AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_ai_ci,?)>0)';
            array_push($parameters,strtolower($search),$search);
        }
        $rowIds=array_map('intval',wquery($sql.' ORDER BY source_modified DESC,id DESC',$parameters)->fetchAll(PDO::FETCH_COLUMN));
    }
    $positions=array_flip($rowIds);
    $visible=$complete ? $rowIds : ($requestedRows===null ? array_slice($rowIds,0,50)
        : array_values(array_filter($requestedRows,static fn(int $id): bool=>isset($positions[$id]))));
    $rows=[];
    foreach (array_chunk($visible,500) as $ids) {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        foreach (wquery("SELECT id, transportation_id, source_modified, summary FROM kontur_logistics_transportations
            WHERE box_id=? AND id IN ($marks)",[$box,...$ids]) as $record) {
            $id=(int)$record['id'];
            $item=json_decode($record['summary'],true,64,JSON_THROW_ON_ERROR);
            $names=[];
            foreach ($item['organizations']??[] as $participant) {
                if (is_string($participant['name']??null) && $participant['name']!=='') $names[$participant['name']]=true;
            }
            $rows[$id]=['rowIndex'=>$id,'rowLabel'=>$positions[$id]+1,'rowActions'=>true,
                'relatedUrl'=>'/kontur-data?id='.$id,
                'values'=>[
                    'A'=>(string)($item['waybillDocument']['number']??''),
                    'B'=>(string)($item['waybillDocument']['date']??''),
                    'C'=>$item['status'],
                    'D'=>implode(', ',array_keys($names)),
                    'E'=>crone_moscow_time($record['source_modified']),
                    'F'=>$record['transportation_id'],
                ]];
        }
    }
    $selected=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $selectedRecord=$selected===false || $box===null ? null : wquery(
        'SELECT id, IF(archive_present=source_modified,archive_present,NULL) AS archive_present FROM kontur_logistics_transportations WHERE box_id=? AND id=?',[$box,$selected])->fetch();
    return ['table'=>$model,'columns'=>$model['columns'],'rows'=>array_values(array_filter(array_replace(array_fill_keys($visible,null),$rows))),
        'rowIds'=>$rowIds,'palette'=>[],'catalogGrid'=>['archive'=>false,'canEdit'=>false,'search'=>$search,
        'relatedLabel'=>'Данные ЭТрН','hasOrganization'=>$box!==null,'selectedRecord'=>$selectedRecord]];
}
