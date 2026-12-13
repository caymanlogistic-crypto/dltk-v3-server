<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTerminalInvoices.php';
require_once __DIR__.'/WorkspaceDiadocPages.php';
require_once __DIR__.'/WorkspaceCarrierInbox.php';

const TERMINAL_RECEIVED_FROM='2026-12-09';

function terminal_received_directory(int $catalog): array {
    $details=workspace_client_catalog_metadata('catalog_details_'.$catalog);
    $directory=[];
    foreach (wquery('SELECT id,name FROM catalog_entries WHERE catalog_id=? ORDER BY active DESC,id',[$catalog]) as $entry) {
        $inns=workspace_terminal_requisite_values($details,(int)$entry['id'])['F'];
        preg_match_all('/(?<!\d)(?:\d{12}|\d{10})(?!\d)/D',$inns,$matches);
        foreach (array_unique($matches[0]) as $inn) $directory[(string)$inn][(int)$entry['id']]=$entry['name'];
    }
    return $directory;
}

function terminal_received_query(array $directory,bool $invoiceConnection=false): string {
    $inns=implode(',',array_fill(0,count($directory),'?'));
    $payable=diadoc_invoice_payable_for_exclusion_sql();
    $fields=$invoiceConnection ? ',ci.register_id,ca.seller_inn,'.carrier_inbox_partner_expr()
        ." AS partner,($payable) AS exclusion_payable" : '';
    $joins=$invoiceConnection ? ' LEFT JOIN carrier_invoice_diadoc_intake ci ON ci.document_id=d.id
        LEFT JOIN carrier_inbox_document_analysis ca ON ca.document_id=d.id AND ca.archive_version=m.archive_version
            AND ca.analysis_version='.CARRIER_INBOX_ANALYSIS_VERSION : '';
    $filter=$invoiceConnection ? diadoc_invoice_connection_condition()
        : "d.document_direction='Inbound' AND COALESCE(d.payload->>'$.IsDeleted','false')<>'true'";
    $eligible=diadoc_invoice_exclusion_source_sql('COALESCE(i.seller_inn,p.inn)');
    return "SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_date,d.document_number,d.document_type,d.type_label,
        NULLIF(d.payload->>'$.Title','null') AS provider_title,m.archive_version,e.evidence,i.id AS invoice_id,i.linked_trips AS invoice_trips,
        COALESCE(i.seller_inn,p.inn) AS terminal_inn$fields
        FROM diadoc_documents d JOIN diadoc_messages m USING (box_id,message_id)
        LEFT JOIN terminal_invoice_documents i ON i.document_id=d.id
        LEFT JOIN (SELECT partner_box_id,MIN(inn) AS inn FROM terminal_received_partners
            GROUP BY partner_box_id HAVING COUNT(*)=1) p ON i.document_id IS NULL AND p.partner_box_id=LOWER(REPLACE(
            SUBSTRING_INDEX(d.payload->>'$.CounteragentBoxId','@',1),'-',''))
        LEFT JOIN terminal_received_evidence e ON e.document_id=d.id AND e.archive_version=m.archive_version$joins
        WHERE $filter AND $eligible AND COALESCE(i.seller_inn,p.inn) IN ($inns)";
}

function terminal_received_connection_allowed(array $row,array $carrierDirectory,array $carrierMaps): bool {
    $carriers=carrier_inbox_document_carriers($row,$carrierDirectory,$carrierMaps);
    return diadoc_invoice_connection_party((bool)$carriers,true,$row['register_id']!==null,
        $row['invoice_id']!==null)==='terminals';
}

function terminal_received_evidence(string $text): array {
    $containers=[];
    foreach (preg_split('/\R/u',$text,-1,PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
        if (!preg_match_all('/(?<![\p{L}\d])[A-ZА-ЯЁ]{4}[\h-]*\d{7}(?![\p{L}\d])/ui',$line,$numbers)) continue;
        $dates=[];
        preg_match_all('/(?<!\d)(?:\d{2}\.\d{2}\.\d{4}|\d{4}-\d{2}-\d{2})(?!\d)/D',$line,$values);
        foreach ($values[0] as $value) {
            $date=terminal_invoice_date($value);
            if ($date!==null) $dates[$date]=true;
        }
        foreach ($numbers[0] as $number) {
            $container=terminal_invoice_container($number);
            if ($container==='') continue;
            $containers[$container]=($containers[$container]??[])+$dates;
        }
    }
    return array_map('array_keys',$containers);
}

function terminal_received_trip_index(array $table,array $directory,array $containers=[]): array {
    $byId=$byName=[];
    foreach ($directory as $inn=>$locations) {
        foreach ($locations as $id=>$name) {
            $byId[$id][]=$inn;
            $byName[rtrim($name,' ')][]=$inn;
        }
    }
    if (!$byId) return [];
    $ids=implode(',',array_fill(0,count($byId),'?'));
    $names=implode(',',array_fill(0,count($byName),'?'));
    $args=[$table['id'],...array_keys($byId),...array_keys($byName)];
    $restrict='';
    if ($containers) {
        $digits=array_values(array_unique(array_map(static fn(string $container): string=>substr($container,-7),$containers)));
        $restrict=" AND RIGHT(REGEXP_REPLACE(COALESCE(r.values_json->>'$.H',''),'[^0-9]',''),7) IN ("
            .implode(',',array_fill(0,count($digits),'?')).')';
        array_push($args,...$digits);
    }
    $index=[];
    $rows=wquery("SELECT r.id,r.row_num,r.archived,rr.entry_id,r.values_json->>'$.E' AS location,
        r.values_json->'$.F' AS trip_date,r.values_json->>'$.H' AS container,r.values_json->>'$.A' AS raw_status,
        v.value AS edited_status,v.active AS status_edited,status_entry.name AS selected_status
        FROM records r LEFT JOIN record_references rr ON rr.record_id=r.id AND rr.field_key='E'
        LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A'
        LEFT JOIN catalog_entries status_entry ON status_entry.id=v.status_id AND status_entry.active=TRUE
        WHERE r.table_id=? AND r.row_num>1 AND ".workspace_archive_row_visible()."
        AND (rr.entry_id IN ($ids) OR (rr.entry_id IS NULL AND r.values_json->>'$.E' COLLATE utf8mb4_bin IN ($names)))".$restrict,$args);
    foreach ($rows as $record) {
        $date=terminal_invoice_date(json_decode($record['trip_date']??'null',true,128,JSON_THROW_ON_ERROR));
        if ($date===null) continue;
        $container=terminal_invoice_container($record['container']);
        if ($container==='') continue;
        $inns=$record['entry_id']===null ? ($byName[rtrim((string)$record['location'],' ')]??[]) : ($byId[(int)$record['entry_id']]??[]);
        $id=(int)$record['id'];
        $trip=['id'=>$id,'row'=>(int)$record['row_num'],'date'=>$date,'container'=>$container,
            'archived'=>(bool)$record['archived'],'cancelled'=>workspace_analytics_trip_cancelled($record)];
        foreach ($inns as $inn) {
            $index[$inn]['ids'][$id]=$trip;
            $index[$inn]['containers'][$container][]=$id;
        }
    }
    return $index;
}

function terminal_received_matches_days(string $container,string $date,?array $dates): bool {
    return $dates!==null && (!$dates || array_any($dates,static fn(string $serviceDate): bool=>
        terminal_invoice_trip_matches(['container'=>$container,'tripDate'=>$date],['container'=>$container,'serviceDate'=>$serviceDate],true)));
}

function terminal_received_indexed_trips(array $index,array $evidence,array $linked): array {
    $links=array_fill_keys($linked,true);
    $picked=array_intersect_key($index['ids']??[],$links);
    foreach ($evidence as $container=>$dates) {
        foreach ($index['containers'][$container]??[] as $id) {
            $trip=$index['ids'][$id];
            if (!$trip['cancelled'] && terminal_received_matches_days($container,$trip['date'],$dates)) $picked[$id]=$trip;
        }
    }
    uasort($picked,static fn(array $a,array $b): int=>[$a['row'],$a['id']]<=>[$b['row'],$b['id']]);
    foreach ($picked as $id=>&$trip) {
        unset($trip['cancelled']);
        $trip['linked']=isset($links[$id]);
    }
    unset($trip);
    return $picked;
}

function terminal_received_trips(array $table,array $locations,array $evidence, array $linked=[],string $search=''): array {
    if (!$locations || (!$evidence && !$linked && $search==='')) return [];
    $slots=implode(',',array_fill(0,count($locations),'?'));
    $parts=[];
    $args=[$table['id'],...array_keys($locations),...array_values($locations)];
    if ($linked) {
        $parts[]='r.id IN ('.implode(',',array_fill(0,count($linked),'?')).')';
        array_push($args,...$linked);
    }
    $containers=array_keys($evidence);
    if ($search!=='') {
        $container=terminal_invoice_container($search);
        if ($container!=='') $containers[]=$container;
        elseif (ctype_digit($search)) { $parts[]='r.row_num=?'; $args[]=(int)$search; }
        else return [];
    }
    if ($containers) {
        $digits=array_values(array_unique(array_map(static fn(string $container): string=>substr($container,-7),$containers)));
        $keys=implode(',',array_fill(0,count($digits),'?'));
        $parts[]="RIGHT(REGEXP_REPLACE(COALESCE(r.values_json->>'$.H',''),'[^0-9]',''),7) IN ($keys)";
        array_push($args,...$digits);
    }
    $records=wquery("SELECT r.id,r.row_num,r.archived,r.values_json,
        v.value AS edited_status,v.active AS status_edited,status_entry.name AS selected_status
        FROM records r LEFT JOIN record_references rr ON rr.record_id=r.id AND rr.field_key='E'
        LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A'
        LEFT JOIN catalog_entries status_entry ON status_entry.id=v.status_id AND status_entry.active=TRUE
        WHERE r.table_id=? AND r.row_num>1 AND ".workspace_archive_row_visible()."
        AND (rr.entry_id IN ($slots) OR (rr.entry_id IS NULL AND r.values_json->>'$.E' COLLATE utf8mb4_bin IN ($slots)))
        AND (".implode(' OR ',$parts).") ORDER BY r.row_num,r.id",$args)->fetchAll();
    $result=[];
    foreach ($records as $record) {
        $values=json_decode($record['values_json'],true,128,JSON_THROW_ON_ERROR);
        $record['raw_status']=$values['A']??'';
        $id=(int)$record['id'];
        $isLinked=in_array($id,$linked,true);
        if (!$isLinked && workspace_analytics_trip_cancelled($record)) continue;
        $container=terminal_invoice_container($values['H']??null);
        $date=terminal_invoice_date($values['F']??null);
        if (!$date || $container==='') continue;
        $matches=terminal_received_matches_days($container,$date,$evidence[$container]??null);
        $manual=!$evidence && $search!=='' && ($search===(string)$record['row_num'] || terminal_invoice_container($search)===$container);
        if (!$isLinked && !$matches && !$manual) continue;
        $result[$id]=['id'=>$id,'row'=>(int)$record['row_num'],'date'=>$date,'container'=>$container,
            'linked'=>$isLinked,'archived'=>(bool)$record['archived']];
    }
    return $result;
}

function terminal_received_record_ids(array $row,?array $editable=null): array {
    $legacy=json_decode($row['invoice_trips']??'[]',true,32,JSON_THROW_ON_ERROR);
    $links=$editable??wquery('SELECT record_id FROM terminal_received_trips WHERE document_id=?',[(int)$row['id']])->fetchAll(PDO::FETCH_COLUMN);
    return [array_values(array_unique(array_map('intval',[...array_values($legacy),...$links]))),array_map('intval',$links)];
}

function terminal_received_row(array $table,array $directory,array $row,string $tripSearch='',
    ?array $tripIndex=null,?array $editableLinks=null,bool $invoiceConnection=false): array {
    $title=(string)$row['provider_title'];
    $locations=$directory[$row['terminal_inn']];
    $evidence=json_decode($row['evidence']??'{}',true,32,JSON_THROW_ON_ERROR);
    $evidence+=terminal_received_evidence($title);
    [$linked,$editableLinks]=terminal_received_record_ids($row,$editableLinks);
    $trips=$tripIndex!==null ? terminal_received_indexed_trips($tripIndex,$evidence,$linked)
        : terminal_received_trips($table,$locations,$evidence,$linked,$tripSearch);
    foreach ($trips as &$trip) $trip['editableLink']=in_array($trip['id'],$editableLinks,true);
    unset($trip);
    $archive=$invoiceConnection ? diadoc_invoice_connection_archive_path($row) : null;
    $result=['id'=>(int)$row['id'],'date'=>$row['document_date'],'number'=>$row['document_number'],
        'title'=>$title,'type'=>$invoiceConnection ? 'Счёт' : (DIADOC_DOCUMENT_LABELS[$row['document_type']]??$row['type_label']),
        'terminal'=>implode(' / ',array_unique($locations)),'containers'=>array_keys($evidence),
        'trips'=>array_values($trips),'invoiceId'=>$row['invoice_id']===null ? null : (int)$row['invoice_id'],
        'archivedDocument'=>$invoiceConnection ? ($archive!==null && is_file($archive)) : $row['archive_version']!==null,
        'recognized'=>$row['evidence']!==null];
    if ($invoiceConnection) $result['archiveVersion']=$row['archive_version'];
    return $result;
}

function terminal_received_document(array $directory,int $id,bool $lock=false,bool $invoiceConnection=false): array {
    if (!$directory || !$id) throw new ApiError('not_found','Входящий документ терминала не найден.',404);
    $rows=wquery(terminal_received_query($directory,$invoiceConnection).' AND d.id=?'.($lock ? ' FOR UPDATE OF d' : ''),
        [...array_keys($directory),$id])->fetchAll();
    if (count($rows)!==1) throw new ApiError('not_found','Входящий документ терминала не найден.',404);
    if ($invoiceConnection) {
        $carrierDirectory=carrier_inbox_directory();
        if (!terminal_received_connection_allowed($rows[0],$carrierDirectory,carrier_inbox_identity_maps($carrierDirectory,true))) {
            throw new ApiError('not_found','Входящий документ терминала не найден.',404);
        }
    }
    return $rows[0];
}

function terminal_received_list(array $table,array $directory,string $search,int $before,bool $cutoff,bool $invoiceConnection=false): array {
    if (!$directory) return ['documents'=>[],'nextBefore'=>null];
    $filter='';
    $args=array_keys($directory);
    if ($search!=='') {
        $filter.=" AND (LOCATE(?,d.document_number)>0 OR LOCATE(?,d.payload->>'$.Title')>0
            OR LOCATE(?,CAST(e.evidence AS CHAR))>0";
        $inns=[];
        foreach ($directory as $inn=>$locations) if (str_contains(mb_strtolower(implode(' ',$locations)),mb_strtolower($search))) $inns[]=$inn;
        if ($inns) {
            $filter.=' OR COALESCE(i.seller_inn,p.inn) IN ('.implode(',',array_fill(0,count($inns),'?')).')';
        }
        $filter.=')';
        array_push($args,$search,$search,$search,...$inns);
    }
    $documents=[];
    $tripIndex=$cutoff || $invoiceConnection ? terminal_received_trip_index($table,$directory) : null;
    $carrierDirectory=$invoiceConnection ? carrier_inbox_directory() : [];
    $carrierMaps=$invoiceConnection ? carrier_inbox_identity_maps($carrierDirectory,true) : [];
    if ($cutoff && !$tripIndex) return ['documents'=>[],'nextBefore'=>null];
    if ($cutoff) {
        $filter.=" AND (JSON_LENGTH(e.evidence)>0 OR JSON_LENGTH(i.linked_trips)>0
            OR EXISTS (SELECT 1 FROM terminal_received_trips l WHERE l.document_id=d.id)
            OR REGEXP_LIKE(COALESCE(d.payload->>'$.Title',''),'[[:alpha:]]{4}[[:space:]-]*[[:digit:]]{7}'))";
    }
    $chunkSize=$cutoff ? 500 : 100;
    do {
        $limit='';
        $range=[];
        if ($before) {
            $date=wquery('SELECT d.document_date FROM diadoc_documents d WHERE d.id=?'.
                ($invoiceConnection ? ' AND '.diadoc_invoice_connection_condition() : ''),[$before])->fetchColumn();
            if ($date===false) throw new ApiError('not_found','Страница документов не найдена.',404);
            $limit=' AND (d.document_date<? OR (d.document_date=? AND d.id<?))';
            $range=[$date,$date,$before];
        }
        $records=wquery(terminal_received_query($directory,$invoiceConnection).$filter.$limit.
            " ORDER BY d.document_date DESC,d.id DESC LIMIT $chunkSize",[...$args,...$range])->fetchAll();
        $byId=[];
        foreach ($records as $row) $byId[(int)$row['id']][]=$row;
        $links=[];
        if ($byId) {
            $slots=implode(',',array_fill(0,count($byId),'?'));
            foreach (wquery("SELECT document_id,record_id FROM terminal_received_trips WHERE document_id IN ($slots)",array_keys($byId)) as $row) {
                $links[(int)$row['document_id']][]=(int)$row['record_id'];
            }
        }
        foreach ($byId as $id=>$versions) {
            $before=$id;
            if (count($versions)!==1) continue;
            if ($invoiceConnection && !terminal_received_connection_allowed($versions[0],$carrierDirectory,$carrierMaps)) continue;
            $item=terminal_received_row($table,$directory,$versions[0],'',
                $tripIndex!==null ? ($tripIndex[$versions[0]['terminal_inn']]??[]) : null,$links[$id]??[],$invoiceConnection);
            if ($cutoff && !array_any($item['trips'],static fn(array $trip): bool=>$trip['date']>=TERMINAL_RECEIVED_FROM)) continue;
            $documents[]=$item;
            if (count($documents)===50) return ['documents'=>$documents,'nextBefore'=>$before];
        }
    } while (count($records)===$chunkSize);
    return ['documents'=>$documents,'nextBefore'=>null];
}

function terminal_received_api(bool $invoiceConnection=false): never {
    crone_require_admin();
    $table=terminal_invoices_access();
    $directory=terminal_received_directory((int)$table['terminalInvoiceCatalog']);
    $method=$_SERVER['REQUEST_METHOD']??'';
    if ($method==='GET') {
        $id=terminal_invoice_id($_GET['id']??null);
        $q=is_string($_GET['q']??null) ? mb_substr(trim($_GET['q']),0,120) : '';
        if ($invoiceConnection && (isset($_GET['id']) || isset($_GET['file']) || ($_GET['archive']??null)==='1')) {
            $source=terminal_received_document($directory,$id,invoiceConnection:true);
            if (isset($_GET['file']) || ($_GET['archive']??null)==='1') {
                $index=$_GET['file']??null;
                if ($index!==null && (!is_string($index) || !ctype_digit($index))) {
                    throw new ApiError('not_found','Файл не найден.',404);
                }
                diadoc_invoice_connection_download($source,$index===null ? null : (int)$index,
                    is_string($_GET['version']??null) ? $_GET['version'] : null);
            }
            json_response(terminal_received_row($table,$directory,$source,$q,invoiceConnection:true)
                +['files'=>diadoc_invoice_connection_files($source)]);
        }
        if ($id) json_response(terminal_received_row($table,$directory,terminal_received_document($directory,$id),$q));
        json_response(terminal_received_list($table,$directory,$q,terminal_invoice_id($_GET['before']??null),
            !$invoiceConnection && ($_GET['current']??null)==='1',$invoiceConnection));
    }
    if ($method!=='POST' || $invoiceConnection) throw new ApiError('method','Метод не поддерживается.',405);
    $input=wbody();
    $document=terminal_invoice_id($input['id']??null);
    $record=terminal_invoice_id($input['trip']??null);
    $link=($input['action']??null)==='link';
    if (!$record || (!$link && ($input['action']??null)!=='unlink')) throw new ApiError('invalid_trip','Выберите рейс.');
    $result=workspace_transaction(static function() use ($table,$directory,$document,$record,$link): array {
        $row=terminal_received_document($directory,$document,true);
        $raw=wquery('SELECT row_num,archived FROM records WHERE table_id=? AND id=? FOR UPDATE',[$table['id'],$record])->fetch();
        $candidate=$raw && !$raw['archived'] ? terminal_received_row($table,$directory,$row,(string)$raw['row_num']) : null;
        if ($link && !in_array($record,array_column($candidate['trips']??[],'id'),true)) {
            throw new ApiError('invalid_trip','Рейс недоступен или относится к другому терминалу.',409);
        }
        $changed=$link
            ? wquery('INSERT IGNORE INTO terminal_received_trips (document_id,record_id) VALUES (?,?)',[$document,$record])
            : wquery('DELETE FROM terminal_received_trips WHERE document_id=? AND record_id=?',[$document,$record]);
        if ($changed->rowCount()) workspace_audit(['row'=>$record,'label'=>'Документ терминала','category'=>'terminal_invoice',
            'action'=>$link ? 'link_terminal_received_trip' : 'unlink_terminal_received_trip','after'=>['document'=>$document]]);
        return terminal_received_row($table,$directory,$row);
    },true);
    json_response($result);
}
