<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceCrone.php';
require_once __DIR__.'/KonturDocumentFields.php';

const KONTUR_DATA_TABS=['etrn'=>'ЭТрН','forwarding'=>'Поручения экспедитору','epl'=>'ЭПЛ'];
const KONTUR_ETRN_FIELDS=[
    'summary.waybillDocument.number'=>'Номер ЭТрН',
    'summary.waybillDocument.date'=>'Дата ЭТрН',
    'summary.status'=>'Статус ЭТрН',
    'summary.organizations'=>'Участники перевозки',
    'modified'=>'Изменено в Контур.Логистике, МСК',
    'id'=>'ID перевозки',
    'info.statusDescription'=>'Описание статуса',
    'info.created'=>'Создано',
    'info.waybillDocument'=>'Реквизиты ЭТрН',
    'info.orderDocument'=>'Реквизиты заказа',
    'info.participants'=>'Стороны перевозки',
    'info.resolvedParticipants'=>'Уточнённые участники',
    'info.vehicles'=>'Транспорт',
    'summary.driver'=>'Водитель',
    'info.cargoInfo'=>'Груз',
    'info.routePoints'=>'Пункты маршрута',
    'info.attachmentDocuments'=>'Сопроводительные документы',
    'info.approvals'=>'Согласования',
    'info.storekeeperApprovals'=>'Подтверждения кладовщиков',
    'info.mintransStatus'=>'Статус в ГИС ЭПД',
    'info.confirmedState'=>'Подтверждённое состояние',
    'titles'=>'Титулы и подписи',
    'info.availableActions'=>'Действия по данным Контура',
    'info.isTest'=>'Тестовая перевозка',
    'info.isTrashed'=>'Удалена',
    'summary.vehicle'=>'Транспорт в реестре',
    'summary.created'=>'Создано по реестру',
    'summary.waybillDocument'=>'Реквизиты ЭТрН по реестру',
    'summary.routePoints'=>'Пункты маршрута по реестру',
    'summary.availableActions'=>'Действия по реестру',
    'summary.isTest'=>'Тестовая запись по реестру',
    'summary.isTrashed'=>'Удалена по реестру',
    'additional'=>'Дополнительные поля API',
];

const KONTUR_EPL_FIELDS=[
    'payload.tripInfo.number'=>'Номер ЭПЛ',
    'payload.tripInfo.date'=>'Дата ЭПЛ',
    'payload.tripInfo.status'=>'Статус ЭПЛ',
    'modified'=>'Изменено в Контур.Логистике, МСК',
    'id'=>'ID путевого листа',
    'payload.tripInfo'=>'Сведения о рейсе',
    'payload.vehicle'=>'Транспорт',
    'payload.driverDetails'=>'Водители',
    'payload.participants'=>'Участники',
    'payload.electronicDocflow'=>'Электронный документооборот',
    'payload.qrCode'=>'QR-код',
    'payload.fuel'=>'Показания топлива и заправки',
    'payload.events'=>'События ЭПЛ',
    'additional'=>'Дополнительные поля API',
];

const KONTUR_FORWARDING_FIELDS=[
    'payload.DocumentNumber'=>'Номер поручения',
    'payload.DocumentDate'=>'Дата поручения',
    'payload.DocflowStatus'=>'Статус поручения',
    'modified'=>'Изменено в Диадоке, МСК',
    'id'=>'ID поручения',
];

function kontur_data_tab(array $query): string {
    $tab=$query['tab']??null;
    return is_string($tab) && isset(KONTUR_DATA_TABS[$tab]) ? $tab : 'etrn';
}

function kontur_data_path(string $tab,array $extra=[]): string {
    if (($_GET['layoutScope']??null)==='system') $extra['layoutScope']='system';
    return '/kontur-data?'.http_build_query(['tab'=>$tab]+$extra,'','&',PHP_QUERY_RFC3986);
}

function kontur_data_selected_id(): ?int {
    return filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: null;
}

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
    if ($path!=='/kontur-data/organization' && kontur_data_tab($_GET)==='forwarding') {
        require_once __DIR__.'/WorkspaceDiadocPages.php';
        diadoc_data_download('LogisticsForwardingOrder',$path==='/kontur-data/archive');
        return;
    }
    $box=kontur_data_box();
    if ($path==='/kontur-data/organization') {
        $json=$box===null ? false : wquery('SELECT payload FROM kontur_logistics_organizations WHERE box_id=?',[$box])->fetchColumn();
        $filename='kontur-organization.json';
    } else {
        $tab=kontur_data_tab($_GET);
        $id=kontur_data_selected_id();
        $row=$box===null || $id===null ? false : kontur_data_records($tab,$box,[$id])[0]??false;
        $archive=$row ? kontur_data_archive($tab,$box,$row) : null;
        if ($path==='/kontur-data/archive') {
            $stream=$archive===null ? false : @fopen($archive,'rb');
            if ($stream===false) throw new ApiError('not_found','Архив не найден.',404);
            header('Cache-Control: no-store');
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="kontur-'.$tab.'-'.$id.'.zip"');
            fpassthru($stream);
            fclose($stream);
            return;
        }
        $json=false;
        if ($row) {
            $data=$tab==='etrn' ? [
                'summary'=>kontur_document_json($row['summary']),
                'detail'=>kontur_document_json($row['detail']),
                'events'=>kontur_data_etrn_events($box,$row['transportation_id']),
            ] : ['document'=>kontur_document_json($row['payload'])];
            $data['documentsXml']=kontur_document_archive_xml($archive);
            $json=json_encode($data,JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        }
        $filename='kontur-'.$tab.'-'.$id.'.json';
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

function kontur_data_labels(string $tab): array {
    $fields=match($tab) {
        'epl'=>KONTUR_EPL_FIELDS,
        'forwarding'=>KONTUR_FORWARDING_FIELDS,
        default=>KONTUR_ETRN_FIELDS,
    };
    if (kontur_data_selected_id()!==null) {
        $fields['xml']='XML титулов и приложений';
        if ($tab==='etrn') $fields['events']='События ЭТрН';
    }
    return $fields;
}

function kontur_data_extra_fields(array $payload,array $fields,string $prefix,array $listed=[]): array {
    foreach ($fields as $field) {
        if (!str_starts_with($field,$prefix.'.')) continue;
        $parts=explode('.',substr($field,strlen($prefix)+1));
        if (count($parts)===1) $listed[]=$parts[0];
    }
    return array_diff_key($payload,array_fill_keys($listed,true));
}

function kontur_data_grid_model(?string $tab=null): array {
    crone_require_admin();
    $tab??=kontur_data_tab($_GET);
    $columns=[];
    foreach (kontur_data_labels($tab) as $path=>$label) {
        $columns[]=['letter'=>column_letter(count($columns)+1),'label'=>$label,'konturField'=>$path,
            'filter'=>false,'readOnly'=>'Данные Контур.Логистики доступны для просмотра.'];
    }
    $key=$tab==='etrn' ? 'kontur-data' : 'kontur-data-'.$tab;
    return ['id'=>0,'directoryKey'=>$key,'slug'=>'catalog-'.$key,'title'=>INTEGRATION_KONTUR_TITLE,
        'personalLayoutForAdmin'=>true,'columns'=>$columns];
}

function kontur_data_records(string $tab,string $box,array $ids): array {
    $marks=implode(',',array_fill(0,count($ids),'?'));
    if ($tab==='etrn') {
        return wquery("SELECT id, transportation_id, source_modified, summary, detail, archive_present
            FROM kontur_logistics_transportations WHERE box_id=? AND id IN ($marks)",[$box,...$ids])->fetchAll();
    }
    return wquery("SELECT id, source_id, source_modified, payload, archive_present
        FROM kontur_logistics_additional_documents WHERE box_id=? AND kind=? AND id IN ($marks)",[$box,$tab,...$ids])->fetchAll();
}

function kontur_data_row_ids(string $tab,string $box,string $search,?int $selection): array {
    $etrn=$tab==='etrn';
    $table=$etrn ? 'kontur_logistics_transportations' : 'kontur_logistics_additional_documents';
    $sourceId=$etrn ? 'transportation_id' : 'source_id';
    $document=$etrn ? 'JSON_ARRAY(summary,detail)' : 'payload';
    $sql="SELECT id FROM $table WHERE box_id=?";
    $params=[$box];
    if (!$etrn) {
        $sql.=' AND kind=?';
        $params[]=$tab;
    }
    if ($selection!==null) {
        $sql.=' AND id=?';
        $params[]=$selection;
    } elseif ($search!=='') {
        $sql.=" AND (INSTR(CONVERT($sourceId USING utf8mb4),?)>0 OR INSTR(
            CAST($document AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_ai_ci,?)>0)";
        array_push($params,strtolower($search),$search);
    }
    return array_map('intval',wquery($sql.' ORDER BY source_modified DESC,id DESC',$params)->fetchAll(PDO::FETCH_COLUMN));
}

function kontur_data_archive(string $tab,string $box,array $record): ?string {
    $stamp=$record['archive_present'];
    if ($stamp===null || $stamp!==$record['source_modified']) return null;
    return match ($tab) {
        'etrn'=>integration_kontur_archive_path($box,$record['transportation_id'],$stamp),
        'epl'=>integration_kontur_epl_archive_path($box,$record['source_id'],$stamp),
        default=>null,
    };
}

function kontur_data_etrn_events(string $box,string $id): array {
    return array_map('kontur_document_json',
        wquery('SELECT payload FROM kontur_logistics_events WHERE box_id=? AND transportation_id=?
            ORDER BY happened_at,event_key',[$box,$id])->fetchAll(PDO::FETCH_COLUMN));
}

function kontur_data_row_values(string $tab,string $box,array $record,array $columns,bool $selected): array {
    $paths=array_column($columns,'konturField');
    if ($tab==='etrn') {
        $detail=kontur_document_json($record['detail']);
        $summary=kontur_document_json($record['summary']);
        $info=$detail['transportationInfo']??[];
        $docflow=$detail['docflow']??[];
        $data=['id'=>$record['transportation_id'],'summary'=>$summary,'info'=>$info,'titles'=>$docflow['titles']??[]];
        if ($selected) $data['events']=kontur_data_etrn_events($box,$record['transportation_id']);
        $data['additional']=array_filter([
            'Реестр'=>kontur_data_extra_fields($summary,$paths,'summary',['id','lastModified']),
            'Карточка'=>kontur_data_extra_fields($info,$paths,'info',['id']),
            'Документооборот'=>array_diff_key($docflow,['titles'=>true]),
            'Ответ API'=>array_diff_key($detail,['transportationInfo'=>true,'docflow'=>true]),
        ]);
    } else {
        $payload=kontur_document_json($record['payload']);
        $data=['id'=>$record['source_id'],'payload'=>$payload,
            'additional'=>kontur_data_extra_fields($payload,$paths,'payload')];
    }
    $data['modified']=crone_moscow_time($record['source_modified']);
    if ($selected) $data['xml']=kontur_document_archive_xml(kontur_data_archive($tab,$box,$record));
    $values=[];
    foreach ($columns as $column) {
        $parts=explode('.',$column['konturField']);
        $value=$data;
        foreach ($parts as $key) {
            $value=is_array($value) ? ($value[$key]??null) : null;
        }
        $values[$column['letter']]=kontur_document_text($value,$parts[array_key_last($parts)]);
    }
    return $values;
}

function kontur_data_grid_data(?array $requestedRows,bool $complete,bool $ignoreToolbar): array {
    $tab=kontur_data_tab($_GET);
    if ($tab==='forwarding') {
        require_once __DIR__.'/WorkspaceDiadocPages.php';
        return diadoc_data_grid_data($requestedRows,$complete,$ignoreToolbar,true);
    }
    $model=kontur_data_grid_model($tab);
    $box=kontur_data_box();
    $selected=kontur_data_selected_id();
    $search=!$ignoreToolbar && is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,160) : '';
    $rowIds=$box===null ? [] : kontur_data_row_ids($tab,$box,$search,$selected);
    $positions=array_flip($rowIds);
    $visible=$complete ? $rowIds : ($requestedRows===null ? array_slice($rowIds,0,50)
        : array_values(array_filter($requestedRows,static fn(int $id): bool=>isset($positions[$id]))));
    $rows=[];
    $selectedRecord=null;
    foreach (array_chunk($visible,500) as $ids) {
        foreach (kontur_data_records($tab,$box,$ids) as $record) {
            $id=(int)$record['id'];
            if ($selected===$id) $selectedRecord=['id'=>$id,'archive'=>kontur_data_archive($tab,$box,$record)!==null];
            $rows[$id]=['rowIndex'=>$id,'rowLabel'=>$positions[$id]+1,'rowActions'=>true,
                'relatedUrl'=>kontur_data_path($tab,['id'=>$id]),
                'values'=>kontur_data_row_values($tab,$box,$record,$model['columns'],$selected===$id)];
        }
    }
    $notice=null;
    if (!$rowIds && $search==='' && $selected===null) {
        if ($tab==='epl' && $box!==null && wquery("SELECT 1 FROM kontur_logistics_additional_cursors
            WHERE box_id=? AND kind='epl'",[$box])->fetchColumn()) {
            $notice='Контур.Логистика не вернула путевые листы за период загрузки.';
        }
    }
    return ['table'=>$model,'columns'=>$model['columns'],'rows'=>array_values(array_filter(array_replace(array_fill_keys($visible,null),$rows))),
        'rowIds'=>$rowIds,'palette'=>[],'konturTab'=>$tab,'catalogGrid'=>['archive'=>false,'canEdit'=>false,'search'=>$search,
        'relatedLabel'=>$tab==='etrn' ? 'Данные ЭТрН' : 'Данные документа','hasOrganization'=>$box!==null,'selectedRecord'=>$selectedRecord,'notice'=>$notice]];
}
