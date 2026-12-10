<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceCrone.php';
require_once __DIR__.'/DiadocArchive.php';

const DIADOC_DOCUMENT_LABELS=[
    'LogisticsForwardingOrder'=>'Поручения экспедитору',
    'LogisticsWaybill'=>'ЭТрН',
    'LogisticsEpl'=>'ЭПЛ',
    'UniversalTransferDocument'=>'УПД',
    'UniversalCorrectionDocument'=>'УКД',
    'Invoice'=>'Счета-фактуры',
    'InvoiceCorrection'=>'Корректировочные счета-фактуры',
    'InvoiceRevision'=>'Исправленные счета-фактуры',
    'InvoiceCorrectionRevision'=>'Исправленные корректировочные счета-фактуры',
    'AcceptanceCertificate'=>'Акты',
    'XmlAcceptanceCertificate'=>'Акты (XML)',
    'ProformaInvoice'=>'Счета',
    'XmlProformaInvoice'=>'Счета (XML)',
    'XmlTorg12'=>'ТОРГ-12',
    'Nonformalized'=>'Неформализованные',
    'Unknown'=>'Прочие',
];

function diadoc_data_tabs(): array {
    static $tabsForRequest=null;
    if ($tabsForRequest!==null) return $tabsForRequest;

    $tabs=['all'=>'Все документы'];
    foreach (wquery('SELECT document_type,MAX(type_label) AS title FROM diadoc_documents WHERE document_date>=?
        GROUP BY document_type ORDER BY title',[diadoc_sync_start()->format('Y-m-d')]) as $entry) {
        $key=$entry['document_type'];
        $tabs[$key]=DIADOC_DOCUMENT_LABELS[$key]??$entry['title'];
    }
    return $tabsForRequest=$tabs+['LogisticsForwardingOrder'=>'Поручения экспедитору'];
}

function diadoc_data_tab(): string {
    $requested=$_GET['tab']??'all';
    if ($requested==='all') return 'all';
    return is_string($requested) && isset(diadoc_data_tabs()[$requested]) ? $requested : 'all';
}

function diadoc_data_path(string $tab,array $extra=[]): string {
    if (($_GET['layoutScope']??null)==='system') $extra['layoutScope']='system';
    return '/diadoc-data?'.http_build_query(['tab'=>$tab]+$extra,'','&',PHP_QUERY_RFC3986);
}

function diadoc_data_model(string $tab,bool $logistics=false): array {
    $title=$logistics ? INTEGRATION_KONTUR_TITLE : INTEGRATION_DIADOC_TITLE;
    $key=$logistics ? 'kontur-data-forwarding' : 'diadoc-data-'.strtolower($tab);
    $columns=[];
    foreach (['A'=>'Дата','B'=>'Номер','C'=>'Тип документа','D'=>'Направление','E'=>'Состояние',
        'F'=>'Файл','G'=>'Архив'] as $letter=>$label) $columns[]=['letter'=>$letter,'label'=>$label];
    return ['id'=>0,'directoryKey'=>$key,'slug'=>'catalog-'.$key,'title'=>$title,'columns'=>$columns];
}

function diadoc_data_record(int $id,string $tab): array|false {
    return wquery('SELECT d.*,m.archive_version,m.pending FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        WHERE d.id=? AND d.document_date>=?'.($tab==='all' ? '' : ' AND d.document_type=?'),
        [$id,diadoc_sync_start()->format('Y-m-d'),...($tab==='all' ? [] : [$tab])])->fetch();
}

function diadoc_data_download(string $tab,bool $archive): void {
    crone_require_admin();
    $id=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $record=$id ? diadoc_data_record($id,$tab) : false;
    if (!$record) throw new ApiError('not_found','Документ не найден.',404);
    $filename='diadoc-'.$id.($archive ? '.zip' : '.json');
    if ($archive) {
        $path=$record['archive_version']===null ? null : diadoc_archive_path($record['box_id'],$record['message_id'],$record['archive_version']);
        $stream=$path===null ? false : @fopen($path,'rb');
        if ($stream===false) throw new ApiError('not_found','Архив ещё не загружен.',404);
    }
    header('Cache-Control: no-store');
    header('Content-Type: '.($archive ? 'application/zip' : 'application/json; charset=utf-8'));
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    if ($archive) {
        fpassthru($stream);
        fclose($stream);
    } else {
        echo $record['payload'];
    }
}

function diadoc_data_route(string $path): void {
    crone_require_admin();
    if (($_SERVER['REQUEST_METHOD']??null)!=='GET') throw new ApiError('method_not_allowed','Доступен только просмотр.',405);
    if ($path==='/diadoc-data') {
        require_once __DIR__.'/Vitrine.php';
        $_GET['catalog']='diadoc-data';
        render_vitrine();
        return;
    }
    diadoc_data_download(diadoc_data_tab(),$path==='/diadoc-data/archive');
}

function diadoc_data_grid_data(?array $requestedRows,bool $complete,bool $ignoreToolbar,bool $logistics=false): array {
    $tab=$logistics ? 'LogisticsForwardingOrder' : diadoc_data_tab();
    $model=diadoc_data_model($tab,$logistics);
    $search=!$ignoreToolbar && is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,160) : '';
    $selected=filter_var($_GET['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: null;
    $where=['document_date>=?'];
    $parameters=[diadoc_sync_start()->format('Y-m-d')];
    if ($tab!=='all') {
        $where[]='document_type=?';
        $parameters[]=$tab;
    }
    if ($selected!==null) {
        $where[]='id=?';
        $parameters[]=$selected;
    } elseif ($search!=='') {
        $where[]='INSTR(CAST(payload AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_0900_ai_ci,?)>0';
        $parameters[]=$search;
    }
    $filter=$where ? ' WHERE '.implode(' AND ',$where) : '';
    $ids=array_map('intval',wquery('SELECT id FROM diadoc_documents'.$filter.' ORDER BY document_date DESC,id DESC',$parameters)->fetchAll(PDO::FETCH_COLUMN));
    $positions=array_flip($ids);
    $visible=$complete ? $ids : ($requestedRows===null ? array_slice($ids,0,50)
        : array_values(array_filter($requestedRows,static fn(int $id): bool=>isset($positions[$id]))));
    $rows=[];
    $selectedRecord=null;
    foreach (array_chunk($visible,500) as $chunk) {
        $keys=implode(',',array_fill(0,count($chunk),'?'));
        foreach (wquery("SELECT d.*,m.archive_version,m.pending FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
            WHERE d.id IN ($keys)",$chunk) as $row) {
            $id=(int)$row['id'];
            $doc=json_decode($row['payload'],true,128,JSON_THROW_ON_ERROR);
            $status=$doc['DocflowStatus']['PrimaryStatus']['StatusText']??$doc['DocumentStatus']??'';
            $direction=match ($row['document_direction']) {
                'Inbound'=> 'Входящий','Outbound'=>'Исходящий','Internal'=>'Внутренний',default=>'',
            };
            $values=['A'=>(new DateTimeImmutable($row['document_date']))->format('d.m.Y'),
                'B'=>$row['document_number'],'C'=>DIADOC_DOCUMENT_LABELS[$row['document_type']]??$row['type_label'],
                'D'=>$direction,'E'=>is_string($status) ? $status : '',
                'F'=>(string)($doc['FileName']??''),'G'=>$row['pending'] ? 'В очереди' : 'Загружен'];
            if ($selected===$id) $selectedRecord=['id'=>$id,'archive'=>$row['archive_version']!==null];
            $rows[$id]=['rowIndex'=>$id,'rowLabel'=>$positions[$id]+1,'rowActions'=>true,'values'=>$values,
                'relatedUrl'=>$logistics ? kontur_data_path('forwarding',['id'=>$id]) : diadoc_data_path($tab,['id'=>$id])];
        }
    }
    $notice=null;
    if (!$ids && $search==='' && $selected===null) {
        $notice=wquery('SELECT 1 FROM diadoc_sync_state LIMIT 1')->fetchColumn()
            ? 'В этой вкладке нет документов за период загрузки.' : 'Документы появятся после загрузки Диадока в CRONE.';
    }
    return ['table'=>$model,'columns'=>$model['columns'],'rows'=>array_values(array_filter(array_replace(array_fill_keys($visible,null),$rows))),
        'rowIds'=>$ids,'palette'=>[],'diadocTab'=>$tab,'konturTab'=>'forwarding',
        'catalogGrid'=>['archive'=>false,'canEdit'=>false,'search'=>$search,'relatedLabel'=>'Данные документа',
            'hasOrganization'=>false,'selectedRecord'=>$selectedRecord,'notice'=>$notice]];
}
