<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocInvoiceRecognition.php';

const CARRIER_INBOX_CUTOFF='2026-12-09';
const CARRIER_INBOX_ANALYSIS_VERSION=2;

function carrier_inbox_available(): bool {
    return workspace_carrier_register_manage_all() && workspace_role_matrix_can('trip.carrier-invoices');
}

function carrier_inbox_require(): void {
    if (!carrier_inbox_available()) throw new ApiError('forbidden','Полученные счета доступны суперадминистратору.',403);
}

function carrier_inbox_directory(): array {
    $entries=[];
    $byInn=[];
    foreach (wquery("SELECT e.id,e.name,e.active,m.value FROM table_definitions t
        JOIN catalog_bindings b ON b.table_id=t.id AND b.field_key='S'
        JOIN catalogs c ON c.id=b.catalog_id AND c.kind='carriers'
        JOIN catalog_entries e ON e.catalog_id=c.id
        LEFT JOIN workspace_meta m ON m.`key`=CONCAT('carrier_details_',e.id)
        WHERE t.slug='vyvoz' ORDER BY e.id") as $row) {
        $id=(int)$row['id'];
        $details=json_decode($row['value']??'{}',true,32,JSON_THROW_ON_ERROR);
        $inn=preg_replace('/\s+/u','',$details['B']??'');
        $inn=preg_match('/^(?:\d{10}|\d{12})$/D',$inn) ? $inn : null;
        $entries[$id]=['name'=>$row['name'],'inn'=>$inn,'active'=>(bool)$row['active'],
            'edoId'=>is_string($details['edoId']??null) ? $details['edoId'] : ''];
        if ($inn!==null) $byInn[$inn][]=$id;
    }
    return [$entries,$byInn];
}

function carrier_inbox_identity_maps(array $directory,bool $invoiceConnection=false): array {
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
    $types=$invoiceConnection ? "'Invoice','UniversalTransferDocument','ProformaInvoice','XmlProformaInvoice'"
        : "'Invoice','UniversalTransferDocument','XmlProformaInvoice'";
    foreach (wquery("SELECT DISTINCT d.box_id,$partner AS partner,meta.meta_value AS seller_inn
        FROM diadoc_documents d CROSS JOIN JSON_TABLE(d.payload, '$.Metadata[*]' COLUMNS (
            meta_key VARCHAR(64) PATH '$.Key', meta_value VARCHAR(160) PATH '$.Value')) meta
        WHERE d.document_direction='Inbound' AND d.document_type IN ($types)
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

function carrier_inbox_document_sql(bool $invoiceConnection=false,bool $scanByType=false): string {
    $partner=carrier_inbox_partner_expr();
    $indexHint=$invoiceConnection && $scanByType ? ' FORCE INDEX (diadoc_document_type_date)' : '';
    $fields=$invoiceConnection ? ',ti.document_id AS terminal_document_id,ti.seller_inn AS terminal_seller_inn' : '';
    $joins=$invoiceConnection ? ' LEFT JOIN terminal_invoice_documents ti ON ti.document_id=d.id' : '';
    $filter=$invoiceConnection ? diadoc_invoice_connection_condition()
        : "d.document_direction='Inbound' AND COALESCE(d.payload->>'$.IsDeleted','false') NOT IN ('true','1')
            AND COALESCE(d.payload->>'$.IsTest','false') NOT IN ('true','1')";
    $payable=diadoc_invoice_payable_for_exclusion_sql();
    return "SELECT d.id,d.box_id,d.message_id,d.entity_id,d.document_date,d.document_number,d.type_label,d.document_type,
        d.payload->>'$.Title' AS title,$partner AS partner,m.archive_version,
        a.document_id AS analyzed,a.seller_inn,a.facts,i.register_id,($payable) AS exclusion_payable$fields
        FROM diadoc_documents d$indexHint LEFT JOIN diadoc_messages m USING (box_id,message_id)
        LEFT JOIN carrier_inbox_document_analysis a ON a.document_id=d.id AND a.archive_version=m.archive_version
            AND a.analysis_version=".CARRIER_INBOX_ANALYSIS_VERSION."
        LEFT JOIN carrier_invoice_diadoc_intake i ON i.document_id=d.id$joins
        WHERE $filter AND ".diadoc_invoice_exclusion_source_sql('a.seller_inn');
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
    $ids=$explicit ?: ($maps[1][$key]??[]);
    if (!$ids || empty($row['exclusion_payable'])) return $ids;
    static $exclusions;
    $exclusions??=diadoc_invoice_exclusions();
    $supplierInns=array_unique(array_map(static fn(int $id): ?string=>$directory[0][$id]['inn']??null,$ids));
    if (count($supplierInns)===1 && isset($exclusions[DIADOC_INVOICE_EXCLUSION_PREFIX.'inn:'.reset($supplierInns)])) return [];
    return $ids;
}

function carrier_inbox_connection_terminal_parties(array $table): array {
    require_once __DIR__.'/WorkspaceTerminalReceived.php';
    $catalog=vitrine_catalog_links($table)['E']['id']??null;
    $directory=$catalog===null ? [] : terminal_received_directory((int)$catalog);
    $partners=[];
    foreach (wquery('SELECT partner_box_id,MIN(inn) AS inn FROM terminal_received_partners
        GROUP BY partner_box_id HAVING COUNT(*)=1') as $row) {
        if (isset($directory[$row['inn']])) $partners[$row['partner_box_id']]=$row['inn'];
    }
    return [$directory,$partners];
}

function carrier_inbox_connection_carriers(array $row,array $directory,array $maps,array $terminalParties): array {
    $carriers=carrier_inbox_document_carriers($row,$directory,$maps);
    [$terminalDirectory,$terminalPartners]=$terminalParties;
    $terminalInn=$row['terminal_seller_inn']??($terminalPartners[$row['partner']]??null);
    $party=diadoc_invoice_connection_party((bool)$carriers,$terminalInn!==null && isset($terminalDirectory[$terminalInn]),
        $row['register_id']!==null,$row['terminal_document_id']!==null);
    return $party==='carriers' ? $carriers : [];
}

function carrier_inbox_members(array $row,ZipArchive $zip): array {
    return diadoc_invoice_connection_members($row,$zip,WORKSPACE_CARRIER_REGISTER_FILE_LIMIT);
}

function carrier_inbox_open_archive(array $row): ?ZipArchive {
    return diadoc_invoice_connection_open_archive($row);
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

function carrier_inbox_text_trip_lines(string $text,bool $serviceLine=false): array {
    $lines=[];
    foreach (preg_split('/\R/u',$text) ?: [] as $line) {
        if (!$serviceLine && preg_match('/сч[её]т|итого|всего/ui',$line)) continue;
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

function carrier_inbox_position_trips(string $text,bool $transportDateLabels=false): array {
    $datePattern=$transportDateLabels
        ? '/\b(?:дата\h+(?:перевозки|рейса|подачи|выгрузки|загрузки|доставки)|загрузка|погрузка|выгрузка|подача|доставка)\b\s*[:№]?\s*(\d{1,2}\.\d{1,2}\.\d{2,4})(?!\d)/ui'
        : '/\bдата\h+(?:выгрузки|загрузки|рейса)\h*[:№]?\h*(\d{1,2}[.]\d{1,2}[.]\d{2,4})(?!\d)/ui';
    $positions=preg_split('/(?=^\h*\d{1,3}\h+Транспортные\h+услуги\b)/mui',$text) ?: [];
    array_shift($positions);
    $trips=[];
    foreach ($positions as $position) {
        $parts=preg_split('/^\h*(?:Итого|Всего\h+к\h+оплате)\h*:/mui',$position,2);
        $lines=preg_split('/\R/u',trim($parts[0]??''),-1,PREG_SPLIT_NO_EMPTY) ?: [];
        $lines=array_values(array_filter($lines,static fn(string $line): bool=>trim($line)!=''));
        if (!$lines || count($lines)>10) continue;
        $position=implode("\n",$lines);
        preg_match_all($datePattern,$position,$dates);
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

function carrier_inbox_xml(string $bytes,?callable $tripReader=null,?callable $proformaTripReader=null): array {
    $tripReader??='carrier_inbox_text_trip_lines';
    $facts=workspace_carrier_register_xml_fields($bytes)??[];
    if (!$facts) return [];
    $xml=new DOMDocument();
    if (!@$xml->loadXML($bytes,LIBXML_NONET) || $xml->doctype) return $facts;
    $xpath=new DOMXPath($xml);
    foreach ($xpath->query('//*[local-name()="СведТов" or local-name()="Строка"]') as $line) {
        $values=[];
        foreach ($xpath->query('.//@* | .//text()',$line) as $item) $values[]=$item->nodeValue;
        $facts['lines']=[...$facts['lines'],...$tripReader(implode(' ',$values))];
    }
    if ($proformaTripReader!==null) {
        foreach ($xpath->query('//*[local-name()="СодСч"]//*[local-name()="СведТовЦенПок"]/@НаимТов') as $label) {
            array_push($facts['lines'],...$proformaTripReader($label->nodeValue));
        }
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

function carrier_inbox_archive_batch(bool $apply,int $limit,int $before=PHP_INT_MAX,int $document=0,int $timeBudget=0,
    bool $invoiceConnection=false): array {
    $scope=$document ? ' AND d.id=?' : " AND d.id<? AND (a.document_id IS NULL
        OR CAST(a.facts->>'$.retryAt' AS UNSIGNED)<=UNIX_TIMESTAMP())";
    $documents=wquery(carrier_inbox_document_sql($invoiceConnection,$document===0).$scope.
        ' AND m.archive_version IS NOT NULL ORDER BY d.id DESC LIMIT '.$limit,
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

function carrier_inbox_trip_index(int $tableId,array $directory,array $containers=[]): array {
    $index=[];
    foreach (carrier_inbox_trip_candidates($tableId,$directory,$containers) as $trip) {
        if ($trip['carrierId']===null) continue;
        $id=$trip['carrierId'];
        unset($trip['carrierId'],$trip['logistId']);
        $index[$id][$trip['container']][]=$trip;
    }
    return $index;
}

function carrier_inbox_carrier_names(array $directory): array {
    $byName=[];
    foreach ($directory[0] as $id=>$carrier) $byName[vitrine_catalog_key($carrier['name'])][]=$id;
    return $byName;
}

function carrier_inbox_trip_carrier_id(int $reference,string $name,array $byName): ?int {
    $ids=$reference ? [$reference] : ($byName[vitrine_catalog_key($name)]??[]);
    return count($ids)===1 ? $ids[0] : null;
}

function carrier_inbox_trip_candidates(int $tableId,array $directory,array $containers): Generator {
    $byName=carrier_inbox_carrier_names($directory);
    $args=[$tableId];
    $restriction='';
    if ($containers) {
        $endings=array_values(array_unique(array_map(static fn(string $container): string=>substr($container,-7),$containers)));
        $restriction=" AND RIGHT(REGEXP_REPLACE(COALESCE(r.values_json->>'$.H',''),'[^0-9]',''),7) IN ("
            .implode(',',array_fill(0,count($endings),'?')).')';
        array_push($args,...$endings);
    }
    foreach (wquery("SELECT r.id,r.row_num,r.archived,r.values_json,ref.entry_id,v.active AS status_edited,v.value AS edited_status,
        status.name AS selected_status FROM records r LEFT JOIN record_references ref ON ref.record_id=r.id AND ref.field_key='S'
        LEFT JOIN cell_versions v ON v.record_id=r.id AND v.field_key='A'
        LEFT JOIN catalog_entries status ON status.id=v.status_id AND status.active=TRUE
        WHERE r.table_id=? AND r.row_num>1 AND ".workspace_archive_row_visible().$restriction,$args) as $row) {
        $raw=json_decode($row['values_json'],true,512,JSON_THROW_ON_ERROR);
        $status=$raw['A']??'';
        $row['raw_status']=is_scalar($status) ? (string)$status : '';
        if (workspace_analytics_trip_cancelled($row)) continue;
        $container=workspace_carrier_register_container($raw['H']??null);
        $date=workspace_carrier_register_date($raw['F']??null);
        if ($container==='' || $date===null) continue;
        $carrierId=carrier_inbox_trip_carrier_id((int)$row['entry_id'],(string)($raw['S']??''),$byName);
        yield ['carrierId'=>$carrierId,'logistId'=>(int)($raw['tripLogistAccountId']??0),
            'id'=>(int)$row['id'],'row'=>(int)$row['row_num'],'date'=>$date,
            'container'=>$container,'archived'=>(bool)$row['archived']];
    }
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

function carrier_inbox_page_item(array $row,array $ids,array $directory,array $index,bool $invoiceConnection=false): array {
    $facts=$row['facts']!==null ? json_decode($row['facts'],true,64,JSON_THROW_ON_ERROR) : [];
    $match=carrier_inbox_matches(empty($facts['conflictingHeader']) ? ($facts['lines']??[]) : [],$ids,$index);
    $match['allOld']=$match['allOld'] && !empty($facts['complete']);
    return $match+['id'=>(int)$row['id'],'number'=>($facts['header']['number']??null)?:$row['document_number'],
        'title'=>$row['title']??'', 'date'=>$row['document_date'],'type'=>$invoiceConnection ? 'Счёт' : $row['type_label'],
        'carrier'=>implode(' / ',array_unique(array_map(static fn(int $id): string=>$directory[0][$id]['name'],$ids))),
        'archive'=>$row['archive_version']!==null && is_file(diadoc_archive_path($row['box_id'],$row['message_id'],$row['archive_version'])),
        'analyzed'=>$row['analyzed']!==null && empty($facts['retryAt']),'complete'=>!empty($facts['complete']),'archiveVersion'=>$row['archive_version'],
        'files'=>$facts['files']??[],'registerId'=>$row['register_id'] ? (int)$row['register_id'] : null,
        'conflictingHeader'=>!empty($facts['conflictingHeader'])];
}

function carrier_inbox_page(array $table,array $query,bool $invoiceConnection=false): array {
    carrier_inbox_require();
    $id=filter_var($query['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if (!$id && array_key_exists('document',$query)) {
        throw new ApiError('not_found','Входящий документ перевозчика не найден.',404);
    }
    $directory=carrier_inbox_directory();
    $maps=carrier_inbox_identity_maps($directory,$invoiceConnection);
    $index=carrier_inbox_trip_index($table['id'],$directory);
    $terminalParties=$invoiceConnection ? carrier_inbox_connection_terminal_parties($table) : [];
    $findCarriers=static fn(array $row): array=>$invoiceConnection
        ? carrier_inbox_connection_carriers($row,$directory,$maps,$terminalParties)
        : carrier_inbox_document_carriers($row,$directory,$maps);
    if ($id) {
        $row=wquery(carrier_inbox_document_sql($invoiceConnection).' AND d.id=?',[$id])->fetch();
        $ids=$row ? $findCarriers($row) : [];
        if (!$ids) throw new ApiError('not_found','Входящий документ перевозчика не найден.',404);
        $item=carrier_inbox_page_item($row,$ids,$directory,$index,$invoiceConnection);
        if ($invoiceConnection) {
            $item['files']=diadoc_invoice_connection_files($row);
        } elseif (!$item['files'] && ($zip=carrier_inbox_open_archive($row))) {
            try {
                foreach (carrier_inbox_members($row,$zip) as $fileIndex=>[$size,$name]) $item['files'][]=['index'=>$fileIndex,'name'=>$name];
            } finally { $zip->close(); }
        }
        return ['document'=>$item];
    }
    $before=filter_var($query['before']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: PHP_INT_MAX;
    $search=is_string($query['q']??null) ? mb_strtolower(mb_substr(trim($query['q']),0,120)) : '';
    $filter=!$invoiceConnection && ($query['fromTrip']??null)==='1';
    if ($invoiceConnection) $search=str_replace('ё','е',$search);
    $rows=[];
    $cursor=null;
    $scope=carrier_inbox_document_sql($invoiceConnection,$invoiceConnection).' AND d.id<? ORDER BY d.id DESC';
    $scanSize=120;
    do {
        $statement=wquery($scope.($invoiceConnection ? ' LIMIT '.$scanSize : ''),[$before]);
        $batch=$invoiceConnection ? $statement->fetchAll() : $statement;
        foreach ($batch as $row) {
            $before=(int)$row['id'];
            $ids=$findCarriers($row);
            if (!$ids) continue;
            $item=carrier_inbox_page_item($row,$ids,$directory,$index,$invoiceConnection);
            if ($filter && $item['allOld']) continue;
            if ($search!=='') {
                $fields=[$item['carrier'],$item['number'],$item['title'],$item['type'],...array_column($item['lines'],'container')];
                $value=mb_strtolower(implode(' ',$fields));
                if ($invoiceConnection) $value=str_replace('ё','е',$value);
                if (!str_contains($value,$search)) continue;
            }
            if (count($rows)===50) { $cursor=$rows[49]['id']; break 2; }
            $rows[]=$item;
        }
    } while ($invoiceConnection && count($batch)===$scanSize);
    return ['documents'=>$rows,'nextBefore'=>$cursor,'cutoff'=>$invoiceConnection ? DIADOC_INVOICE_CONNECTION_FROM : CARRIER_INBOX_CUTOFF];
}

function carrier_inbox_source(int $id,bool $invoiceConnection=false): array {
    carrier_inbox_require();
    $directory=carrier_inbox_directory();
    $row=wquery(carrier_inbox_document_sql($invoiceConnection).' AND d.id=?',[$id])->fetch();
    if ($row) {
        $maps=carrier_inbox_identity_maps($directory,$invoiceConnection);
        $carriers=$invoiceConnection
            ? carrier_inbox_connection_carriers($row,$directory,$maps,carrier_inbox_connection_terminal_parties(workspace_table('vyvoz')))
            : carrier_inbox_document_carriers($row,$directory,$maps);
    }
    if (empty($carriers)) {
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

function carrier_inbox_api(array $table,bool $invoiceConnection=false): never {
    carrier_inbox_require();
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD']==='GET') {
        if ($invoiceConnection && (isset($_GET['file']) || ($_GET['archive']??null)==='1')) {
            $id=filter_var($_GET['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $index=$_GET['file']??null;
            if (!$id || ($index!==null && (!is_string($index) || !ctype_digit($index)))) {
                throw new ApiError('not_found','Входящий документ перевозчика не найден.',404);
            }
            diadoc_invoice_connection_download(carrier_inbox_source($id,true),$index===null ? null : (int)$index,
                is_string($_GET['version']??null) ? $_GET['version'] : null);
        }
        if (isset($_GET['file']) && is_string($_GET['file']) && ctype_digit($_GET['file'])) {
            $id=filter_var($_GET['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if (!$id) throw new ApiError('not_found','Входящий документ перевозчика не найден.',404);
            carrier_inbox_download($id,(int)$_GET['file'],is_string($_GET['version']??null) ? $_GET['version'] : null);
        }
        json_response(carrier_inbox_page($table,$_GET,$invoiceConnection));
    }
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $body=wbody();
        $id=filter_var($body['document']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$id) throw new ApiError('not_found','Входящий документ не найден.',404);
        $row=carrier_inbox_source($id,$invoiceConnection);
        $result=carrier_inbox_extract($row,true);
        if ($result===null) throw new ApiError('archive','Оригинал пока недоступен в архиве Диадока.',409);
        if (!carrier_inbox_store($row,$result)) throw new ApiError('archive_changed','Архив обновился. Повторите распознавание.',409);
        $directory=carrier_inbox_directory();
        if (!carrier_inbox_document_carriers(array_replace($row,['seller_inn'=>$result['inn']]),$directory,carrier_inbox_identity_maps($directory))) {
            throw new ApiError('carrier_mismatch','Реквизиты продавца в оригинале требуют проверки.',409);
        }
        json_response(carrier_inbox_page($table,['document'=>$id],$invoiceConnection));
    }
    header('Allow: GET, POST');
    throw new ApiError('method_not_allowed','Метод не поддерживается.',405);
}
