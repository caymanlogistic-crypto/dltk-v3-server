<?php
declare(strict_types=1);

const CARRIER_INBOX_CUTOFF='2026-12-09';
const CARRIER_INBOX_ANALYSIS_VERSION=2;

function carrier_inbox_available(): bool {
    return workspace_carrier_register_manage_all() && workspace_role_matrix_can('trip.carrier-invoices');
}

function carrier_inbox_require(): void {
    if (!carrier_inbox_available()) throw new ApiError('forbidden','Полученные счета доступны суперадминистратору.',403);
}

function carrier_inbox_partner_expr(string $alias='d'): string {
    return "LOWER(REPLACE(SUBSTRING_INDEX($alias.payload->>'$.CounteragentBoxId','@',1),'-',''))";
}

function carrier_inbox_directory(): array {
    $entries=[];
    $byInn=[];
    foreach (wquery("SELECT e.id,e.name,m.value FROM table_definitions t
        JOIN catalog_bindings b ON b.table_id=t.id AND b.field_key='S'
        JOIN catalogs c ON c.id=b.catalog_id AND c.kind='carriers'
        JOIN catalog_entries e ON e.catalog_id=c.id
        LEFT JOIN workspace_meta m ON m.`key`=CONCAT('carrier_details_',e.id)
        WHERE t.slug='vyvoz' ORDER BY e.id") as $row) {
        $id=(int)$row['id'];
        $details=json_decode($row['value']??'{}',true,32,JSON_THROW_ON_ERROR);
        $inn=preg_replace('/\s+/u','',$details['B']??'');
        $inn=preg_match('/^(?:\d{10}|\d{12})$/D',$inn) ? $inn : null;
        $entries[$id]=['name'=>$row['name'],'inn'=>$inn];
        if ($inn!==null) $byInn[$inn][]=$id;
    }
    return [$entries,$byInn];
}

function carrier_inbox_identity_maps(array $directory): array {
    [$entries,$byInn]=$directory;
    $confirmed=[];
    foreach (wquery('SELECT b.box_id,b.partner_box_id,b.carrier_id FROM carrier_invoice_diadoc_boxes b
        JOIN carrier_invoice_profiles p ON p.carrier_id=b.carrier_id AND p.organization_key=b.organization_key') as $row) {
        $id=(int)$row['carrier_id'];
        if (isset($entries[$id])) $confirmed[$row['box_id'].'/'.$row['partner_box_id']]=[$id];
    }
    $evidence=[];
    $partner=carrier_inbox_partner_expr();
    foreach (wquery("SELECT DISTINCT d.box_id,$partner AS partner,a.seller_inn FROM carrier_inbox_document_analysis a
        JOIN diadoc_documents d ON d.id=a.document_id JOIN diadoc_messages m USING (box_id,message_id)
        WHERE a.seller_inn IS NOT NULL AND a.archive_version=m.archive_version AND a.analysis_version=?",
        [CARRIER_INBOX_ANALYSIS_VERSION]) as $row) {
        if (is_string($row['partner']) && preg_match('/^[0-9a-f]{32}$/D',$row['partner'])) {
            $evidence[$row['box_id'].'/'.$row['partner']][$row['seller_inn']]=true;
        }
    }
    foreach (wquery("SELECT DISTINCT d.box_id,$partner AS partner,meta.meta_value AS seller_inn
        FROM diadoc_documents d CROSS JOIN JSON_TABLE(d.payload, '$.Metadata[*]' COLUMNS (
            meta_key VARCHAR(64) PATH '$.Key', meta_value VARCHAR(160) PATH '$.Value')) meta
        WHERE d.document_direction='Inbound' AND d.document_type IN ('Invoice','UniversalTransferDocument','XmlProformaInvoice')
        AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
        AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1') AND meta.meta_key='SellerInn'
        AND REGEXP_LIKE(meta.meta_value,'^([0-9]{10}|[0-9]{12})$')") as $row) {
        if (is_string($row['partner']) && preg_match('/^[0-9a-f]{32}$/D',$row['partner'])) {
            $evidence[$row['box_id'].'/'.$row['partner']][$row['seller_inn']]=true;
        }
    }
    $verified=[];
    foreach ($evidence as $key=>$inns) {
        if (count($inns)!==1) continue;
        $inn=array_key_first($inns);
        if (isset($byInn[$inn])) $verified[$key]=$byInn[$inn];
    }
    return [$confirmed,$verified];
}

function carrier_inbox_document_sql(): string {
    $partner=carrier_inbox_partner_expr();
    return "SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_date,d.document_number,d.type_label,d.document_type,
        d.payload->>'$.Title' AS title,$partner AS partner,m.archive_version,
        a.document_id AS analyzed,a.seller_inn,a.facts,i.register_id
        FROM diadoc_documents d LEFT JOIN diadoc_messages m USING (box_id,message_id)
        LEFT JOIN carrier_inbox_document_analysis a ON a.document_id=d.id AND a.archive_version=m.archive_version
            AND a.analysis_version=".CARRIER_INBOX_ANALYSIS_VERSION."
        LEFT JOIN carrier_invoice_diadoc_intake i ON i.document_id=d.id
        WHERE d.document_direction='Inbound' AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')";
}

function carrier_inbox_document_carriers(array $row,array $directory,array $maps): array {
    if (($row['seller_inn']??null)==='!') return [];
    $key=$row['box_id'].'/'.$row['partner'];
    $explicit=$maps[0][$key]??[];
    $inn=$row['seller_inn']??null;
    if ($inn!==null) {
        $ids=$directory[1][$inn]??[];
        if (!$explicit) return $ids;
        if (!$ids && $directory[0][$explicit[0]]['inn']===null) return $explicit;
        return array_values(array_intersect($explicit,$ids));
    }
    return $explicit ?: ($maps[1][$key]??[]);
}

function carrier_inbox_members(array $row,ZipArchive $zip): array {
    [$members,$parents]=workspace_carrier_register_diadoc_members($zip);
    $files=[];
    foreach ($members as $index=>[$size,$name,$entity]) {
        $seen=[];
        while ($entity!==$row['entity_id'] && isset($parents[$entity]) && !isset($seen[$entity])) {
            $seen[$entity]=true;
            $entity=$parents[$entity];
        }
        if ($entity===$row['entity_id']) $files[$index]=[$size,$name];
    }
    return $files;
}

function carrier_inbox_open_archive(array $row): ?ZipArchive {
    if (!$row['archive_version']) return null;
    $zip=new ZipArchive();
    $path=diadoc_archive_path($row['box_id'],$row['message_id'],$row['archive_version']);
    return is_file($path) && $zip->open($path,ZipArchive::RDONLY)===true ? $zip : null;
}

function carrier_inbox_trip_lines(array $lines): array {
    $unique=[];
    foreach ($lines as $item) {
        $container=workspace_carrier_register_container($item['container']??null);
        if (!preg_match('/^[A-Z]{4}\d{7}$/D',$container)) continue;
        $date=workspace_carrier_register_date($item['date']??null);
        $unique[$container.'/'.($date??'')]=['container'=>$container,'date'=>$date];
    }
    foreach ($unique as $key=>$item) {
        if ($item['date']!==null) unset($unique[$item['container'].'/']);
    }
    return array_values($unique);
}

function carrier_inbox_text_trip_lines(string $text): array {
    $lines=[];
    foreach (preg_split('/\R/u',$text) ?: [] as $line) {
        if (preg_match('/сч[её]т|итого|всего/ui',$line)) continue;
        preg_match_all('/(?<![\p{L}\d])[A-ZА-Я]{4}[\h-]*\d{7}(?![\p{L}\d])/ui',$line,$containers);
        if (!$containers[0]) continue;
        preg_match_all('/(?<!\d)(?:\d{1,2}[.\/]\d{1,2}[.\/]\d{2,4}|\d{4}-\d{2}-\d{2})(?!\d)/u',$line,$dates);
        $dates=array_values(array_unique(array_filter(array_map(
            static fn(string $date): ?string=>workspace_carrier_register_date(str_replace('/','.',$date)),$dates[0]))));
        foreach ($containers[0] as $container) $lines[]=['container'=>$container,'date'=>count($dates)===1 ? $dates[0] : null];
        if (count($lines)>=500) break;
    }
    return $lines;
}

function carrier_inbox_position_trips(string $text): array {
    $positions=preg_split('/(?=^\h*\d{1,3}\h+Транспортные\h+услуги\b)/mui',$text) ?: [];
    array_shift($positions);
    $trips=[];
    foreach ($positions as $position) {
        $parts=preg_split('/^\h*(?:Итого|Всего\h+к\h+оплате)\h*:/mui',$position,2);
        $lines=preg_split('/\R/u',trim($parts[0]??''),-1,PREG_SPLIT_NO_EMPTY) ?: [];
        $lines=array_values(array_filter($lines,static fn(string $line): bool=>trim($line)!=''));
        if (!$lines || count($lines)>10) continue;
        $position=implode("\n",$lines);
        preg_match_all('/\bдата\h+(?:выгрузки|загрузки|рейса)\h*[:№]?\h*(\d{1,2}[.]\d{1,2}[.]\d{2,4})(?!\d)/ui',$position,$dates);
        preg_match_all('/(?<![\p{L}\d])[A-ZА-Я]{4}[\h-]*\d{7}(?![\p{L}\d])/ui',$position,$containers);
        $dates=array_values(array_unique(array_filter(array_map('workspace_carrier_register_date',$dates[1]))));
        $containers=array_values(array_unique(array_map('workspace_carrier_register_container',$containers[0])));
        if (count($dates)===1 && count($containers)===1) $trips[]=['container'=>$containers[0],'date'=>$dates[0]];
    }
    return $trips;
}

function carrier_inbox_pdf_seller(string $text): ?string {
    if (!preg_match('/^\h*(?:поставщик|продавец|исполнитель)\b(.+?)(?=^\h*(?:покупатель|заказчик)\b)/msui',
        mb_substr($text,0,5000),$seller)) return null;
    preg_match_all('/ИНН\h*(?:\/\h*КПП)?\h*[:№]?\s*(?:\(\h*(?:исполнитель|поставщик)\h*\)\h*:?\h*)?(\d{12}|\d{10})(?!\d)/ui',
        $seller[1],$numbers);
    $inns=array_values(array_unique($numbers[1]));
    return count($inns)===1 ? $inns[0] : null;
}

function carrier_inbox_pdf(string $bytes,bool $ocr): array {
    $path=tempnam(private_dir(),'carrier-inbox-');
    if ($path===false) throw new ApiError('archive','Не удалось открыть оригинал.',503);
    try {
        if (file_put_contents($path,$bytes)!==strlen($bytes)) throw new ApiError('archive','Не удалось открыть оригинал.',503);
        $text=['method'=>'text','text'=>workspace_carrier_register_tool('pdftotext',['-layout','-l','11','-enc','UTF-8',$path,'-'])];
        $pageBreaks=substr_count($text['text'],"\f");
        $readable=(bool)preg_match('/[\p{L}\d]{4}/u',$text['text']);
        if (!$readable && $ocr) $text=workspace_carrier_register_document_text($path,'application/pdf');
    } finally { @unlink($path); }
    $facts=workspace_carrier_register_text_fields($text);
    if ($text['method']==='text' && ($inn=carrier_inbox_pdf_seller($text['text']))!==null) $facts['sellerInn']=$inn;
    $facts['lines']=[...$facts['lines'],...carrier_inbox_text_trip_lines($text['text']),...carrier_inbox_position_trips($text['text'])];
    $facts['complete']=$readable && $pageBreaks>0 && $pageBreaks<11;
    return $facts;
}

function carrier_inbox_xml(string $bytes): array {
    $facts=workspace_carrier_register_xml_fields($bytes)??[];
    if (!$facts) return [];
    $xml=new DOMDocument();
    if (!@$xml->loadXML($bytes,LIBXML_NONET) || $xml->doctype) return $facts;
    $xpath=new DOMXPath($xml);
    foreach ($xpath->query('//*[local-name()="СведТов" or local-name()="Строка"]') as $line) {
        $values=[];
        foreach ($xpath->query('.//@* | .//text()',$line) as $item) $values[]=$item->nodeValue;
        $facts['lines']=[...$facts['lines'],...carrier_inbox_text_trip_lines(implode(' ',$values))];
    }
    return $facts;
}

function carrier_inbox_extract(array $row,bool $ocr=false,?int $deadline=null): ?array {
    $zip=carrier_inbox_open_archive($row);
    if (!$zip) return null;
    $items=[];
    $sellers=[];
    $files=[];
    $header=[];
    $scanned=0;
    $total=0;
    $complete=true;
    try {
        foreach (carrier_inbox_members($row,$zip) as $index=>[$size,$name]) {
            if ($deadline!==null && hrtime(true)>=$deadline) return ['deferred'=>true];
            $ext=strtolower(pathinfo($name,PATHINFO_EXTENSION));
            if (!in_array($ext,['pdf','xml','xlsx','xls','png','jpg','jpeg','webp','tif','tiff','sig','sgn'],true)) continue;
            $files[]=['index'=>$index,'name'=>$name];
            if (in_array($ext,['sig','sgn'],true)) continue;
            if (++$scanned>20 || ($total+=$size)>24_000_000) { $complete=false; break; }
            if (!in_array($ext,['pdf','xml','xlsx'],true)) {
                $complete=false;
                if (!$ocr) continue;
            }
            $bytes=$zip->getFromIndex($index);
            if (!$bytes) { $complete=false; continue; }
            try {
                $data=match($ext) {
                    'pdf'=>carrier_inbox_pdf($bytes,$ocr),
                    'xml'=>carrier_inbox_xml($bytes),
                    default=>workspace_carrier_register_zip_file($name,$bytes,['snapshot'=>wjson(['columns'=>[],'trips'=>[]])])['extracted']??[],
                };
            } catch (ApiError) { $complete=false; continue; }
            $complete=$complete && $data && ($data['complete']??true) && count($data['lines']??[])<500;
            if (isset($data['sellerInn'])) $sellers[$data['sellerInn']]=true;
            if (!empty($data['invoice'])) {
                $key=(string)$data['invoice'].'/'.($data['invoiceDate']??'');
                $header[$key]=['number'=>$data['invoice'],'date'=>$data['invoiceDate']??null,
                    'total'=>workspace_carrier_register_minor($data['total']??null)];
            }
            foreach ($data['lines']??[] as $line) {
                if (count($items)>=1000) { $complete=false; break; }
                $items[]=$line;
            }
        }
    } finally { $zip->close(); }
    $inn=count($sellers)===1 ? (string)array_key_first($sellers) : ($sellers ? '!' : null);
    return ['inn'=>$inn,'facts'=>['header'=>count($header)===1 ? reset($header) : null,
        'lines'=>carrier_inbox_trip_lines($items),'files'=>$files,'ocr'=>$ocr,'complete'=>$complete,'conflictingHeader'=>count($header)>1]];
}

function carrier_inbox_store(array $row,array $result): bool {
    return workspace_transaction(static function() use ($row,$result): bool {
        $current=wquery('SELECT archive_version FROM diadoc_messages WHERE box_id=? AND message_id=? FOR UPDATE',
            [$row['box_id'],$row['message_id']])->fetchColumn();
        if ($current!==$row['archive_version']) return false;
        wquery("INSERT INTO carrier_inbox_document_analysis(document_id,archive_version,analysis_version,seller_inn,facts)
            VALUES(?,?,?,?,?) AS proposed ON DUPLICATE KEY UPDATE
            facts=IF(carrier_inbox_document_analysis.archive_version=proposed.archive_version
                AND carrier_inbox_document_analysis.analysis_version=proposed.analysis_version
                AND ((proposed.facts->>'$.retryAt' IS NOT NULL AND carrier_inbox_document_analysis.facts->>'$.retryAt' IS NULL)
                    OR (carrier_inbox_document_analysis.facts->>'$.ocr'='true' AND proposed.facts->>'$.ocr'='false')),
                carrier_inbox_document_analysis.facts,proposed.facts),
            seller_inn=COALESCE(proposed.seller_inn,IF(carrier_inbox_document_analysis.archive_version=proposed.archive_version,
                carrier_inbox_document_analysis.seller_inn,NULL)),
            archive_version=proposed.archive_version,analysis_version=proposed.analysis_version",
            [$row['id'],$row['archive_version'],CARRIER_INBOX_ANALYSIS_VERSION,$result['inn'],wjson($result['facts'])]);
        return true;
    });
}

function carrier_inbox_archive_batch(bool $apply,int $limit,int $before=PHP_INT_MAX,int $document=0,int $timeBudget=0): array {
    $scope=$document ? ' AND d.id=?' : " AND d.id<? AND (a.document_id IS NULL
        OR CAST(a.facts->>'$.retryAt' AS UNSIGNED)<=UNIX_TIMESTAMP())";
    $documents=wquery(carrier_inbox_document_sql().$scope.' AND m.archive_version IS NOT NULL ORDER BY d.id DESC LIMIT '.$limit,
        [$document ?: $before])->fetchAll();
    $result=['mode'=>$apply ? 'apply' : 'check','considered'=>0,'analyzed'=>0,'withSellerEvidence'=>0,
        'missingArchive'=>0,'rotatedArchive'=>0,'deferred'=>0,'nextBefore'=>null];
    $deadline=$timeBudget ? hrtime(true)+$timeBudget*1_000_000_000 : null;
    foreach ($documents as $row) {
        if ($deadline!==null && hrtime(true)>=$deadline) break;
        $result['considered']++;
        $result['nextBefore']=(int)$row['id'];
        $extracted=carrier_inbox_extract($row,deadline:$deadline);
        if ($extracted===null || !empty($extracted['deferred'])) {
            $result[$extracted===null ? 'missingArchive' : 'deferred']++;
            if ($apply && $deadline!==null) {
                carrier_inbox_store($row,['inn'=>null,'facts'=>['ocr'=>false,'retryAt'=>time()+3600]]);
            }
            continue;
        }
        if ($apply && !carrier_inbox_store($row,$extracted)) { $result['rotatedArchive']++; continue; }
        if ($extracted['inn'] && $extracted['inn']!=='!') $result['withSellerEvidence']++;
        $result['analyzed']++;
    }
    if ($result['considered']===count($documents) && count($documents)<$limit) $result['nextBefore']=null;
    return $result;
}

function carrier_inbox_trip_index(int $tableId,array $directory): array {
    $byName=[];
    foreach ($directory[0] as $id=>$carrier) $byName[vitrine_catalog_key($carrier['name'])][]=$id;
    $index=[];
    foreach (wquery("SELECT r.id,r.row_num,r.archived,r.values_json,ref.entry_id,v.active AS status_edited,v.value AS edited_status,
        status.name AS selected_status FROM records r LEFT JOIN record_references ref ON ref.record_id=r.id AND ref.field_key='S'
        LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A'
        LEFT JOIN catalog_entries status ON status.id=v.status_id AND status.active=TRUE
        WHERE r.table_id=? AND r.row_num>1 AND ".workspace_archive_row_visible(),[$tableId]) as $row) {
        $raw=json_decode($row['values_json'],true,512,JSON_THROW_ON_ERROR);
        $status=$raw['A']??'';
        $row['raw_status']=is_scalar($status) ? (string)$status : '';
        if (workspace_analytics_trip_cancelled($row)) continue;
        $container=workspace_carrier_register_container($raw['H']??null);
        $date=workspace_carrier_register_date($raw['F']??null);
        if ($container==='' || $date===null) continue;
        $ids=$row['entry_id'] ? [(int)$row['entry_id']] : ($byName[vitrine_catalog_key((string)($raw['S']??''))]??[]);
        if (count($ids)!==1) continue;
        $index[$ids[0]][$container][]=['id'=>(int)$row['id'],'row'=>(int)$row['row_num'],'date'=>$date,
            'container'=>$container,'archived'=>(bool)$row['archived']];
    }
    return $index;
}

function carrier_inbox_matches(array $lines,array $carrierIds,array $index): array {
    $matches=[];
    $allOld=(bool)$lines;
    foreach ($lines as $line) {
        $candidates=[];
        foreach ($carrierIds as $id) foreach ($index[$id][$line['container']]??[] as $trip) {
            if ($line['date']!==null && abs((new DateTimeImmutable($line['date']))->diff(new DateTimeImmutable($trip['date']))->days)>14) continue;
            $candidates[$trip['id']]=$trip;
        }
        $unique=$line['date']!==null && count($candidates)===1;
        $allOld=$allOld && $unique && reset($candidates)['date']<CARRIER_INBOX_CUTOFF;
        $matches[]=$line+['trips'=>array_values(array_slice($candidates,0,20,true)),'unique'=>$unique];
    }
    return ['lines'=>$matches,'allOld'=>$allOld];
}

function carrier_inbox_page_item(array $row,array $ids,array $directory,array $index): array {
    $facts=$row['facts']!==null ? json_decode($row['facts'],true,64,JSON_THROW_ON_ERROR) : [];
    $match=carrier_inbox_matches(empty($facts['conflictingHeader']) ? ($facts['lines']??[]) : [],$ids,$index);
    $match['allOld']=$match['allOld'] && !empty($facts['complete']);
    return $match+['id'=>(int)$row['id'],'number'=>($facts['header']['number']??null)?:$row['document_number'],
        'title'=>$row['title']??'', 'date'=>$row['document_date'],'type'=>$row['type_label'],
        'carrier'=>implode(' / ',array_unique(array_map(static fn(int $id): string=>$directory[0][$id]['name'],$ids))),
        'archive'=>$row['archive_version']!==null && is_file(diadoc_archive_path($row['box_id'],$row['message_id'],$row['archive_version'])),
        'analyzed'=>$row['analyzed']!==null && empty($facts['retryAt']),'complete'=>!empty($facts['complete']),'archiveVersion'=>$row['archive_version'],
        'files'=>$facts['files']??[],'registerId'=>$row['register_id'] ? (int)$row['register_id'] : null,
        'conflictingHeader'=>!empty($facts['conflictingHeader'])];
}

function carrier_inbox_page(array $table,array $query): array {
    carrier_inbox_require();
    $id=filter_var($query['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id && array_key_exists('document',$query)) {
        throw new ApiError('not_found','Входящий документ перевозчика не найден.',404);
    }
    $directory=carrier_inbox_directory();
    $maps=carrier_inbox_identity_maps($directory);
    $index=carrier_inbox_trip_index($table['id'],$directory);
    if ($id) {
        $row=wquery(carrier_inbox_document_sql().' AND d.id=?',[$id])->fetch();
        $ids=$row ? carrier_inbox_document_carriers($row,$directory,$maps) : [];
        if (!$ids) throw new ApiError('not_found','Входящий документ перевозчика не найден.',404);
        $item=carrier_inbox_page_item($row,$ids,$directory,$index);
        if (!$item['files'] && ($zip=carrier_inbox_open_archive($row))) {
            try {
                foreach (carrier_inbox_members($row,$zip) as $fileIndex=>[$size,$name]) $item['files'][]=['index'=>$fileIndex,'name'=>$name];
            } finally { $zip->close(); }
        }
        return ['document'=>$item];
    }
    $before=filter_var($query['before']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: PHP_INT_MAX;
    $search=is_string($query['q']??null) ? mb_strtolower(mb_substr(trim($query['q']),0,120)) : '';
    $filter=($query['fromTrip']??null)==='1';
    $rows=[];
    $cursor=null;
    foreach (wquery(carrier_inbox_document_sql().' AND d.id<? ORDER BY d.id DESC',[$before]) as $row) {
        $ids=carrier_inbox_document_carriers($row,$directory,$maps);
        if (!$ids) continue;
        $item=carrier_inbox_page_item($row,$ids,$directory,$index);
        if ($filter && $item['allOld']) continue;
        if ($search!=='' && !str_contains(mb_strtolower(implode(' ',[$item['carrier'],$item['number'],$item['title'],$item['type'],
            ...array_column($item['lines'],'container')])),$search)) continue;
        if (count($rows)===50) { $cursor=$rows[49]['id']; break; }
        $rows[]=$item;
    }
    return ['documents'=>$rows,'nextBefore'=>$cursor,'cutoff'=>CARRIER_INBOX_CUTOFF];
}

function carrier_inbox_source(int $id): array {
    carrier_inbox_require();
    $directory=carrier_inbox_directory();
    $row=wquery(carrier_inbox_document_sql().' AND d.id=?',[$id])->fetch();
    if (!$row || !carrier_inbox_document_carriers($row,$directory,carrier_inbox_identity_maps($directory))) {
        throw new ApiError('not_found','Входящий документ перевозчика не найден.',404);
    }
    return $row;
}

function carrier_inbox_download(int $id,int $index,?string $version): never {
    $row=carrier_inbox_source($id);
    if (!is_string($row['archive_version']) || $version===null || !hash_equals($row['archive_version'],$version)) {
        throw new ApiError('archive_changed','Архив обновился. Откройте карточку заново.',409);
    }
    $zip=carrier_inbox_open_archive($row);
    if (!$zip) throw new ApiError('not_found','Архив оригинала недоступен.',404);
    try {
        $member=carrier_inbox_members($row,$zip)[$index]??null;
        $data=$member ? $zip->getFromIndex($index) : false;
        if (!$member || !is_string($data)) throw new ApiError('not_found','Файл не найден.',404);
    } finally { $zip->close(); }
    header('Cache-Control: no-store');
    header('Content-Type: application/octet-stream');
    header('X-Content-Type-Options: nosniff');
    header("Content-Disposition: attachment; filename=\"document\"; filename*=UTF-8''".rawurlencode($member[1]));
    echo $data;
    exit;
}

function carrier_inbox_api(array $table): never {
    carrier_inbox_require();
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD']==='GET') {
        if (isset($_GET['file']) && is_string($_GET['file']) && ctype_digit($_GET['file'])) {
            $id=filter_var($_GET['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) throw new ApiError('not_found','Входящий документ перевозчика не найден.',404);
            carrier_inbox_download($id,(int)$_GET['file'],is_string($_GET['version']??null) ? $_GET['version'] : null);
        }
        json_response(carrier_inbox_page($table,$_GET));
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $body=wbody();
        $id=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id) throw new ApiError('not_found','Входящий документ не найден.',404);
        $row=carrier_inbox_source($id);
        $result=carrier_inbox_extract($row,true);
        if ($result===null) throw new ApiError('archive','Оригинал пока недоступен в архиве Диадока.',409);
        if (!carrier_inbox_store($row,$result)) throw new ApiError('archive_changed','Архив обновился. Повторите распознавание.',409);
        $directory=carrier_inbox_directory();
        if (!carrier_inbox_document_carriers(array_replace($row,['seller_inn'=>$result['inn']]),$directory,carrier_inbox_identity_maps($directory))) {
            throw new ApiError('carrier_mismatch','Реквизиты продавца в оригинале требуют проверки.',409);
        }
        json_response(carrier_inbox_page($table,['document'=>$id]));
    }
    header('Allow: GET, POST');
    throw new ApiError('method_not_allowed','Метод не поддерживается.',405);
}
