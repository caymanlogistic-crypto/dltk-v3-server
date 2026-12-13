<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocCarrierServices.php';
require_once __DIR__.'/WorkspaceDiadocCarrierWorkbookServices.php';

const DIADOC_INVOICE_TRIP_READING_VERSION=9;
const DIADOC_INVOICE_TRIP_DATES=['дата перевозки','дата рейса','дата доставки','дата доставки ктк','дата выгрузки','дата загрузки','дата подачи'];
const DIADOC_INVOICE_TRIP_CONTAINERS=['номер контейнера','№ контейнера','контейнер','номер ктк','№ ктк'];

function diadoc_invoice_trip_source(array $row,array $matches): string {
    $flags=(int)$row['register_flags'];
    if ($flags & DIADOC_REGISTER_IN_PACKAGE) return 'package';
    if (count($matches)===1) {
        $register=$matches[0];
        $path=diadoc_invoice_connection_archive_path($register);
        if ($path!==null && is_file($path)) return 'register:'.$register['id'].':'.$register['archive_version'].':'.$register['archive_member'];
    }
    if ($matches || ($flags & (DIADOC_REGISTER_REQUESTED|DIADOC_REGISTER_AMBIGUOUS))) return 'awaiting_register';
    return 'invoice';
}

function diadoc_invoice_trip_readings(array $invoiceIds): array {
    if (!$invoiceIds) return [];
    return array_column(wquery('SELECT invoice_id,invoice_archive_version,source_key,reading FROM diadoc_invoice_trip_readings
        WHERE parser_version=? AND invoice_id IN ('.implode(',',array_fill(0,count($invoiceIds),'?')).')',
        [DIADOC_INVOICE_TRIP_READING_VERSION,...$invoiceIds])->fetchAll(),null,'invoice_id');
}

function diadoc_invoice_trip_display(array $invoice,string $source,?array $saved): array {
    if ($source==='awaiting_register') return ['state'=>'awaiting_register','source'=>'register','pairs'=>[]];
    if ($saved===null || $saved['invoice_archive_version']!==$invoice['archive_version'] || $saved['source_key']!==$source) {
        return ['state'=>'pending','source'=>null,'pairs'=>[]];
    }
    return json_decode($saved['reading'],true,32,JSON_THROW_ON_ERROR);
}

function diadoc_invoice_trip_date_hint(array $invoice,?string $inn): array {
    $title=$invoice['invoice_title']??'';
    $title=preg_replace('/(\bот\h+\d{1,2}\.\d{1,2}\.)(\d{2})(?!\d)/iu','${1}20${2}',$title)??$title;
    $printed=diadoc_invoice_printed_references($title);
    if (count($printed)>1) return [];
    $date=reset($printed)['date']??null;
    $provider=$invoice['provider_document_date']??'';
    if (in_array($invoice['document_type'],['ProformaInvoice','XmlProformaInvoice'],true) &&
        preg_match('/^(?:\d{4}-\d{2}-\d{2}|\d{2}\.\d{2}\.\d{4})$/D',$provider)) {
        $structured=workspace_carrier_register_date($provider);
        if ($date!==null && $structured!==null && $date!==$structured) return [];
        $date??=$structured;
    }
    if ($date===null) return [];
    return ['invoiceDateHint'=>$date,'invoiceDateToleranceDays'=>in_array($inn,['507601715377','2508116471'],true) ? 7 : null];
}

function diadoc_invoice_trip_period(?string $from,?string $to,bool $estimated,int $days): string {
    if ($from===null) return 'date_missing';
    $last=$to??$from;
    if ($estimated && $days>0) $last=(new DateTimeImmutable($last))->modify('+'.$days.' days')->format('Y-m-d');
    if ($last<CARRIER_INBOX_CUTOFF) return 'old_period';
    if ($estimated || $from<CARRIER_INBOX_CUTOFF) return 'date_review';
    return 'not_found';
}

function diadoc_invoice_trip_result(array $trips,?string $from,?string $to,bool $estimated,int $days,bool $terminal): array {
    $period=diadoc_invoice_trip_period($from,$to,$estimated,$days);
    if ($period!=='not_found' && (!$estimated || $period!=='date_review')) return ['state'=>$period];
    if ($estimated && $days>0) {
        $to=(new DateTimeImmutable($to??$from))->modify('+'.$days.' days')->format('Y-m-d');
        $from=(new DateTimeImmutable($from))->modify('-'.$days.' days')->format('Y-m-d');
    }
    $candidates=[];
    foreach ($trips as $trip) {
        if ($trip['archived'] || $trip['date']<CARRIER_INBOX_CUTOFF) continue;
        if ($trip['date']>=$from && $trip['date']<=($to??$from)) $candidates[$trip['id']]=$trip['row'];
    }
    if ($estimated) {
        return ['state'=>count($candidates)>1 ? 'ambiguous' : ($candidates ? 'possible' : 'date_review'),
            'row'=>count($candidates)===1 ? reset($candidates) : null];
    }
    if (!$candidates && $terminal) {
        // A terminal service can be on another day. Show that as a possible trip, not a date match.
        foreach ($trips as $trip) {
            if ($trip['archived'] || $trip['date']<CARRIER_INBOX_CUTOFF) continue;
            if (terminal_received_matches_days($trip['container'],$trip['date'],[$from,$to??$from])) $candidates[$trip['id']]=$trip['row'];
        }
        return ['state'=>count($candidates)>1 ? 'ambiguous' : ($candidates ? 'possible' : 'not_found'),
            'row'=>count($candidates)===1 ? reset($candidates) : null];
    }
    return ['state'=>count($candidates)>1 ? 'ambiguous' : ($candidates ? 'found' : 'not_found'),
        'row'=>count($candidates)===1 ? reset($candidates) : null];
}

function diadoc_invoice_trip_evidence(array $reading,bool $terminal,?string $inn,array $directories): array {
    if ($inn===null || ($reading['serviceReview']??'')==='revoked') return $reading;
    $containers=array_values(array_unique(array_filter([
        ...array_column($reading['pairs'],'container'),...($reading['undated']??[]),...array_column($reading['services']??[],'container'),
    ],static fn($container): bool => is_string($container) && preg_match('/^[A-Z]{4}\d{7}$/D',$container)===1)));
    $trips=[];
    if ($containers && ($table=workspace_table('vyvoz'))) {
        if ($terminal) {
            foreach (terminal_received_trips($table,$directories[1][$inn]??[],array_fill_keys($containers,[])) as $trip) {
                $trips[$trip['container']][]=$trip;
            }
        } else {
            $ids=$directories[0][1][$inn]??[];
            $index=carrier_inbox_trip_index((int)$table['id'],$directories[0],$containers);
            foreach ($ids as $id) foreach ($index[$id]??[] as $container=>$rows) {
                foreach ($rows as $trip) $trips[$container][]=$trip;
            }
        }
    }
    $hint=$reading['invoiceDateHint']??null;
    $days=$reading['invoiceDateToleranceDays']??0;
    $resolve=static function(?string $container,?string $date,?string $until=null) use ($trips,$hint,$days,$terminal): array {
        $found=diadoc_invoice_trip_result($trips[$container]??[],$date??$hint,$until,$date===null,$days,$terminal);
        if ($container===null && !in_array($found['state'],['old_period','date_review'],true)) $found['state']='container_missing';
        return $found;
    };
    foreach ($reading['pairs'] as $index=>$pair) {
        $reading['pairResults'][$index]=$resolve($pair['container'],$pair['date']);
    }
    foreach ($reading['undated']??[] as $container) $reading['undatedResults'][$container]=$resolve($container,null);
    foreach (['services','carrierRates'] as $group) foreach ($reading[$group]??[] as $index=>$line) {
        $day=$line['date']??null;
        $ambiguous=false;
        $stated=$terminal ? null : diadoc_carrier_invoice_position_date($line['label']??'',$ambiguous);
        if ($ambiguous || ($day!==null && $stated!==null && $day!==$stated)) {
            $reading[$group][$index]['tripResult']=['state'=>'date_review'];
            $reading[$group][$index]['dateConflict']=true;
            continue;
        }
        if ($day===null && $stated!==null) $reading[$group][$index]['date']=$stated;
        $reading[$group][$index]['tripResult']=$resolve($line['container']??null,$day??$stated,$line['dateTo']??null);
    }
    return $reading;
}

function diadoc_invoice_trip_pairs(array $lines): array {
    return array_values(array_filter(carrier_inbox_trip_lines($lines),static fn(array $pair): bool=>$pair['date']!==null));
}

function diadoc_invoice_trip_columns(array $rows): ?array {
    $fallback=null;
    foreach ($rows as $offset=>$cells) {
        $labels=array_map(static fn(string $cell): string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',$cell)??$cell)),$cells);
        $containers=array_keys(array_intersect($labels,DIADOC_INVOICE_TRIP_CONTAINERS));
        if (count($containers)!==1) continue;
        $dates=array_keys(array_intersect($labels,DIADOC_INVOICE_TRIP_DATES));
        $numbers=array_keys(array_intersect($labels,['№','№ п/п','п/п']));
        $number=count($numbers)===1 ? $numbers[0] : false;
        if (count($dates)===1) return [$offset,$dates[0],$containers[0],$number,$labels[$dates[0]]];
        if ($number!==false) $fallback??=[$offset,null,$containers[0],$number,null];
    }
    return $fallback;
}

function diadoc_invoice_trip_workbook(array $sheets,bool $truncated=false): array {
    $pairs=[];
    $undated=[];
    $dateFields=[];
    $missing=0;
    $registries=array_values(array_filter($sheets,static fn(array $sheet): bool=>mb_strtolower(trim($sheet['name']))==='реестр'));
    if (count($registries)===1) $sheets=$registries;
    foreach ($sheets as $sheet) {
        $rows=array_values($sheet['rows']);
        $columns=diadoc_invoice_trip_columns($rows);
        if ($columns===null) {
            if ($rows) $truncated=true;
            continue;
        }
        [$offset,$dateColumn,$containerColumn,$number,$dateLabel]=$columns;
        if ($dateLabel!==null) $dateFields[$dateLabel]=true;
        foreach (array_slice($rows,$offset+1) as $cells) {
            $date=$dateColumn===null ? '' : ($cells[$dateColumn]??'');
            $container=workspace_carrier_register_container($cells[$containerColumn]??'');
            if ($number!==false && !ctype_digit(trim($cells[$number]??''))) continue;
            if ($number===false && trim($date)==='' && $container==='') continue;
            $containerValid=preg_match('/^[A-Z]{4}\d{7}$/D',$container)===1;
            if (($date=workspace_carrier_register_date($date))===null || !$containerValid) {
                if ($containerValid) $undated[]=$container;
                $missing++;
                continue;
            }
            $pairs[]=['container'=>$container,'date'=>$date];
        }
    }
    return ['pairs'=>diadoc_invoice_trip_pairs($pairs),'complete'=>!$truncated && $missing===0,'missing'=>$missing,
        'dateField'=>count($dateFields)===1 ? array_key_first($dateFields) : null,'undated'=>$undated,'structuredRows'=>true];
}

function diadoc_invoice_trip_explicit_line(string $line): array {
    $lines=carrier_inbox_text_trip_lines($line);
    if (count($lines)===1 && $lines[0]['date']!==null &&
        preg_match('/\bдата\h+(?:перевозки|рейса|подачи|выгрузки|загрузки|доставки)\h*[:№]?\h*'
            .'(\d{1,2}\.\d{1,2}\.\d{2,4}|\d{4}-\d{2}-\d{2})(?!\d)/iu',$line,$date) &&
        $lines[0]['date']===workspace_carrier_register_date($date[1])) return $lines;
    return array_map(static fn(array $item): array=>['container'=>$item['container'],'date'=>null],$lines);
}

function diadoc_invoice_trip_text_lines(string $text,bool $register,bool $ocr): array {
    $text=preg_replace('/\R/u',"\n",$text)??$text;
    $data=workspace_carrier_register_text_fields(['method'=>$ocr ? 'ocr' : 'text','text'=>$text]);
    $strict=workspace_carrier_register_text_service($text,$data['total']??null);
    $identified=array_column(carrier_inbox_trip_lines(carrier_inbox_text_trip_lines($text)),'container');
    if ($register && $strict) return ['pairs'=>diadoc_invoice_trip_pairs($strict),'complete'=>!$ocr,'missing'=>0,'undated'=>$identified];
    $pairs=carrier_inbox_position_trips($text,true);
    if ($register) {
        foreach (explode("\n",$text) as $line) {
            if (!preg_match('/^\h*\d{1,2}\.\d{1,2}\.\d{2,4}(?=\h)/',$line)) continue;
            $linePairs=carrier_inbox_text_trip_lines($line);
            if (count($linePairs)===1 && $linePairs[0]['date']!==null) $pairs[]=$linePairs[0];
        }
    }
    else {
        foreach (explode("\n",$text) as $line) {
            array_push($pairs,...diadoc_invoice_trip_explicit_line($line));
        }
    }
    $pairs=diadoc_invoice_trip_pairs($pairs);
    $explicit=$strict && diadoc_invoice_trip_pairs($strict)===$pairs;
    return ['pairs'=>$pairs,'complete'=>!$ocr && $explicit,'missing'=>0,'undated'=>$identified];
}

function diadoc_invoice_trip_file(array $file,bool $register,int $deadline,?int $expectedTotal=null): array {
    $bytes=$file['bytes'];
    $ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
    if (in_array($ext,['xls','xlsx'],true)) {
        $truncated=false;
        $book=$ext==='xlsx' ? diadoc_invoice_presentation_xlsx($bytes,$truncated)
            : (($workbook=diadoc_invoice_presentation_workbook_stream($bytes))===null ? [] : diadoc_invoice_presentation_xls($workbook,$truncated));
        $services=$register && !$truncated ? diadoc_carrier_extended_workbook_services($book,$expectedTotal) : [];
        if ($register && !$truncated && !$services && $expectedTotal===null) $services=diadoc_carrier_register_services($book);
        return diadoc_invoice_trip_workbook($book,$truncated)+['services'=>$services];
    }
    if ($ext==='xml') {
        $lines=carrier_inbox_xml($bytes,'diadoc_invoice_trip_explicit_line')['lines']??[];
        return ['pairs'=>diadoc_invoice_trip_pairs($lines),'complete'=>false,'missing'=>0,
            'undated'=>array_column(carrier_inbox_trip_lines($lines),'container')];
    }
    if (!in_array($ext,['pdf','jpg','jpeg','png','webp','tif','tiff'],true)) return ['pairs'=>[],'complete'=>false,'missing'=>0];
    $path=tempnam(private_dir(),'diadoc-trip-reading-');
    if ($path===false) throw new RuntimeException('Cannot open a local copy of the Diadoc original');
    try {
        if (file_put_contents($path,$bytes)!==strlen($bytes)) throw new RuntimeException('Cannot read the complete original');
        $ocr=$ext!=='pdf';
        if ($ocr) $text=workspace_carrier_register_tool('tesseract',[$path,'stdout','-l','rus+eng','--psm','6'],$deadline);
        else {
            $text=workspace_carrier_register_tool('pdftotext',['-layout','-l','11','-enc','UTF-8',$path,'-'],$deadline);
            if (!preg_match('/[\p{L}\d]{4}/u',$text)) {
                $ocr=true;
                $text=workspace_carrier_register_pdf_ocr($path,3,$deadline)??'';
            }
        }
        $incomplete=$ocr || substr_count($text,"\f")>10;
        $services=$incomplete ? [] : ($register ? diadoc_carrier_pdf_register_services($text) : diadoc_carrier_invoice_services($text));
        if (!$incomplete && !$register && !$services && hrtime(true)<$deadline) {
            $raw=workspace_carrier_register_tool('pdftotext',['-raw','-l','11','-enc','UTF-8',$path,'-'],$deadline);
            if (substr_count($raw,"\f")<=10) $services=diadoc_carrier_invoice_services($raw);
        }
        return diadoc_invoice_trip_text_lines($text,$register,$incomplete)+['services'=>$services];
    } finally { @unlink($path); }
}

function diadoc_invoice_trip_extract(array $invoice,string $source,?string $inn,int $deadline): array {
    $register=$source!=='invoice';
    $file=null;
    if (!$register) $file=diadoc_separate_register_original($invoice,DIADOC_PRESENTATION_WORKBOOK_BYTES);
    elseif ($source!=='awaiting_register' && $inn!==null) {
        [$record,$ambiguous]=diadoc_invoice_resolve_register($invoice,$inn);
        if (!$ambiguous && $record!==null && ($zip=diadoc_invoice_connection_open_archive($record))!==null) {
            try {
                $index=(int)$record['archive_member'];
                $member=diadoc_invoice_connection_members($record,$zip,DIADOC_PRESENTATION_WORKBOOK_BYTES)[$index]??null;
                if ($member && ($bytes=$zip->getFromIndex($index))!==false) $file=['name'=>$member[1],'bytes'=>$bytes];
            } finally { $zip->close(); }
        }
    }
    $reading=$file===null ? ['pairs'=>[],'complete'=>false,'missing'=>0]
        : diadoc_invoice_trip_file($file,$register,$deadline,diadoc_invoice_register_meta_total($invoice));
    $undated=array_unique($reading['undated']??[]);
    if (empty($reading['structuredRows'])) $undated=array_diff($undated,array_column($reading['pairs'],'container'));
    $undated=array_values($undated);
    $state=$undated || ($reading['pairs'] && !$reading['complete']) ? 'partial' : ($reading['pairs'] ? 'ready' : 'empty');
    return ['state'=>$state,'source'=>$register ? 'register' : 'invoice','pairs'=>$reading['pairs'],'undated'=>$undated,
        'missing'=>$reading['missing'],'dateField'=>$reading['dateField']??null,'services'=>$reading['services']??[]];
}

function diadoc_invoice_trip_reading_batch(int $limit=40,int $budget=23): array {
    $all=wquery(diadoc_invoice_catalog_query().' ORDER BY d.id DESC')->fetchAll();
    $table=wquery("SELECT id,slug FROM table_definitions WHERE slug='vyvoz'")->fetch();
    if (!$table) return ['processed'=>0,'pairs'=>0];
    $table['id']=(int)$table['id'];
    $directories=diadoc_invoice_catalog_directories($table);
    $boxes=[]; $exclusions=diadoc_invoice_exclusions(); $invoices=[]; $requests=[];
    foreach ($all as $row) {
        [$party,$inn]=diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions);
        if (!in_array($party,['carriers','terminals'],true)) continue;
        $invoices[(int)$row['id']]=[$row,$inn,$party];
        if (((int)$row['register_flags'] & DIADOC_REGISTER_PACKAGE_CHECKED)===0 && ($lookup=diadoc_invoice_register_lookup($row,$inn))!==null) {
            $requests[]=$lookup;
        }
    }
    $matches=diadoc_invoice_register_matches($requests);
    $cached=diadoc_invoice_trip_readings(array_keys($invoices));
    $deadline=hrtime(true)+$budget*1_000_000_000;
    $outcome=['processed'=>0,'pairs'=>0];
    foreach ($invoices as $id=>[$row,$inn,$party]) {
        if ($outcome['processed']>=$limit || hrtime(true)>=$deadline) break;
        $source=diadoc_invoice_trip_source($row,$matches[$id]??[]);
        $path=diadoc_invoice_connection_archive_path($row);
        if ($source==='awaiting_register' || $path===null || !is_file($path)) continue;
        if (($cached[$id]['invoice_archive_version']??null)===$row['archive_version'] && $cached[$id]['source_key']===$source) continue;
        $itemDeadline=min($deadline,hrtime(true)+8_000_000_000);
        $reading=$party==='terminals' ? diadoc_terminal_service_reading($id,$directories,$itemDeadline)
            : diadoc_invoice_trip_extract($row,$source,$inn,$itemDeadline);
        if ($reading===null) continue;
        if (hrtime(true)>=$itemDeadline && !$reading['pairs'] && !$reading['undated']) continue;
        wquery('INSERT INTO diadoc_invoice_trip_readings (invoice_id,invoice_archive_version,source_key,parser_version,reading,checked_at)
            VALUES (?,?,?,?,?,UTC_TIMESTAMP(6)) AS proposed ON DUPLICATE KEY UPDATE invoice_archive_version=proposed.invoice_archive_version,
                source_key=proposed.source_key,parser_version=proposed.parser_version,reading=proposed.reading,checked_at=proposed.checked_at',
            [$id,$row['archive_version'],$source,DIADOC_INVOICE_TRIP_READING_VERSION,wjson($reading)]);
        $outcome['processed']++;
        $outcome['pairs']+=count($reading['pairs']);
    }
    return $outcome;
}

function diadoc_terminal_service_reading(int $id,array $directories,int $deadline): ?array {
    require_once __DIR__.'/WorkspaceTerminalInvoiceServiceRecognition.php';
    try {
        $details=terminal_invoice_recognition_document($id,$deadline,$directories);
    } catch (ApiError $error) {
        if ($error->httpStatus>=500) return null;
        $details=['status'=>'review','source'=>null,'lines'=>[]];
    }
    $services=[];
    $notes=['service_unmapped'=>'Поле требует проверки','container_missing'=>'Контейнер не указан',
        'service_date_missing'=>'Дата услуги не указана','operation_unspecified'=>'Подвид ТО требует проверки'];
    foreach ($details['lines'] as $line) {
        $mapping=$line['mapping'];
        $field=$mapping['field']??null;
        $fields=$field===null ? [] : array_values(array_unique(array_filter([$field,$mapping['displayField']??null])));
        $note=implode(' · ',array_values(array_intersect_key($notes,array_fill_keys($line['issues']??[],true))));
        $services[]=['label'=>$line['service']??'Наименование требует проверки','amountMinor'=>$line['actualMinor'],
            'container'=>$line['container']??null,'date'=>$line['serviceFrom']??null,'dateTo'=>$line['serviceTo']??null,
            'fields'=>$fields,'fieldLabel'=>$mapping['label']??null,'source'=>$details['source'],'note'=>$note];
    }
    return ['state'=>$details['status'],'source'=>$details['source'],'pairs'=>[],'undated'=>[],'services'=>$services];
}
