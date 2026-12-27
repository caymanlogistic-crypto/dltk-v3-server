<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceDiadocCarrierServices.php';
require_once __DIR__.'/WorkspaceDiadocCarrierWorkbookServices.php';
require_once __DIR__.'/WorkspaceDiadocReferencedPdfRegister.php';
require_once __DIR__.'/WorkspaceDiadocHistoricalUpd.php';

const DIADOC_INVOICE_TRIP_READING_VERSION=16;
const DIADOC_INVOICE_TRIP_SUPPORTED_VERSION=9;
const DIADOC_INVOICE_XML_TRIP_READING_VERSION=12;
const DIADOC_SIGNED_CARRIER_TRIP_READING_VERSION=17;
const DIADOC_INVOICE_TRIP_TOLERANCE_DAYS=7;
const DIADOC_INVOICE_TRIP_DATES=['дата перевозки','дата рейса','дата доставки','дата доставки ктк','дата выгрузки','дата загрузки','дата подачи'];
const DIADOC_INVOICE_TRIP_CONTAINERS=['номер контейнера','№ контейнера','контейнер','номер ктк','№ ктк'];
const DIADOC_INVOICE_TRIP_EXPLICIT_DATE='дата\h+(?:перевозки|рейса|подачи|выгрузки|загрузки|доставки)\h*[:№]?\h*'
    .'(\d{1,2}\.\d{1,2}\.\d{2,4}|\d{4}-\d{2}-\d{2})(?!\d)';

function diadoc_invoice_trip_source(array $row,array $matches): string {
    $flags=(int)$row['register_flags'];
    if ($flags & DIADOC_REGISTER_IN_PACKAGE) return 'package';
    if (count($matches)===1) {
        $register=$matches[0];
        $path=diadoc_invoice_connection_archive_path($register);
        if ($path!==null && is_file($path)) {
            $source='register:'.$register['id'].':'.$register['archive_version'].':'.$register['archive_member'];
            $referencedVersion=(int)($register['referenced_pdf_version']??0);
            if ($referencedVersion>0) return $source.':pdf'.$referencedVersion;
            $workbookVersion=(int)($register['chasovskikh_workbook_version']??0);
            return $workbookVersion>0 ? $source.':chasovskikh'.$workbookVersion : $source;
        }
    }
    if ($matches || ($flags & (DIADOC_REGISTER_REQUESTED|DIADOC_REGISTER_AMBIGUOUS))) return 'awaiting_register';
    return 'invoice';
}

function diadoc_invoice_trip_readings(array $invoiceIds): array {
    if (!$invoiceIds) return [];
    return array_column(wquery('SELECT invoice_id,invoice_archive_version,source_key,parser_version,reading
        FROM diadoc_invoice_trip_readings WHERE parser_version BETWEEN ? AND ? AND invoice_id IN ('
            .implode(',',array_fill(0,count($invoiceIds),'?')).')',
        [DIADOC_INVOICE_TRIP_SUPPORTED_VERSION,max(DIADOC_INVOICE_TRIP_READING_VERSION,DIADOC_INVOICE_XML_TRIP_READING_VERSION,
            DIADOC_HISTORICAL_UPD_READING_VERSION,DIADOC_SIGNED_CARRIER_TRIP_READING_VERSION),
            ...$invoiceIds])->fetchAll(),null,'invoice_id');
}

function diadoc_invoice_trip_display(array $invoice,string $source,?array $saved): array {
    if ($saved!==null && $saved['invoice_archive_version']===$invoice['archive_version'] && $saved['source_key']===$source) {
        return diadoc_historical_upd_display($invoice,json_decode($saved['reading'],true,32,JSON_THROW_ON_ERROR));
    }
    return $source==='awaiting_register' ? ['state'=>'awaiting_register','source'=>'register','pairs'=>[]]
        : ['state'=>'pending','source'=>null,'pairs'=>[]];
}

function diadoc_invoice_trip_date_hint(array $invoice): array {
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
    return ['invoiceDateHint'=>$date,'invoiceDateToleranceDays'=>DIADOC_INVOICE_TRIP_TOLERANCE_DAYS];
}

function diadoc_invoice_trip_result(array $trips,?string $from,?string $to,bool $estimated): array {
    if ($from===null) return ['state'=>'date_missing'];
    $to??=$from;
    if ($from>$to) return ['state'=>'date_review'];
    $earliest=(new DateTimeImmutable($from))->modify('-'.DIADOC_INVOICE_TRIP_TOLERANCE_DAYS.' days')->format('Y-m-d');
    $latest=(new DateTimeImmutable($to))->modify('+'.DIADOC_INVOICE_TRIP_TOLERANCE_DAYS.' days')->format('Y-m-d');
    if (!$estimated && $to<CARRIER_INBOX_CUTOFF) return ['state'=>'old_period'];
    if ($estimated && $latest<CARRIER_INBOX_CUTOFF) return ['state'=>'date_missing'];
    $exact=$withinTolerance=$otherExact=$otherWithinTolerance=[];
    foreach ($trips as $trip) {
        if ($trip['archived'] || $trip['date']<CARRIER_INBOX_CUTOFF) continue;
        $inPeriod=$trip['date']>=$from && $trip['date']<=$to;
        if ($trip['date']<$earliest || $trip['date']>$latest) continue;
        if (isset($trip['carrierIssue'])) {
            if ($inPeriod) $otherExact[$trip['id']]=$trip;
            $otherWithinTolerance[$trip['id']]=$trip;
        } else {
            if ($inPeriod) $exact[$trip['id']]=$trip;
            $withinTolerance[$trip['id']]=$trip;
        }
    }
    $candidates=!$estimated && $exact ? $exact : $withinTolerance;
    if ($candidates) return ['state'=>count($candidates)>1 ? 'ambiguous' : 'found',
        'row'=>count($candidates)===1 ? reset($candidates)['row'] : null];
    $other=!$estimated && $otherExact ? $otherExact : $otherWithinTolerance;
    if (count($other)>1) return ['state'=>'ambiguous','row'=>null];
    if (!$other) return ['state'=>'not_found','row'=>null];
    $candidate=reset($other);
    return ['state'=>$candidate['carrierIssue'],'row'=>$candidate['row']];
}

function diadoc_invoice_trip_containers(array $reading): array {
    return array_values(array_unique(array_filter([
        ...array_column($reading['pairs']??[],'container'),...($reading['undated']??[]),...array_column($reading['services']??[],'container'),
    ],static fn($container): bool => is_string($container) && preg_match('/^[A-Z]{4}\d{7}$/D',$container)===1)));
}

function diadoc_invoice_trip_lookup(array $containers,bool $terminal,array $directories): array {
    if (!$containers) return [];
    $table=workspace_table('vyvoz');
    $all=array_values(array_unique(array_merge(...array_values($containers))));
    $trips=[];
    if ($terminal) {
        $terminalDirectory=array_intersect_key($directories[1],$containers);
        $index=terminal_received_trip_index($table,$terminalDirectory,$all);
        foreach ($containers as $inn=>$values) foreach ($values as $container) {
            foreach ($index[$inn]['containers'][$container]??[] as $id) {
                $trip=$index[$inn]['ids'][$id];
                if (!$trip['cancelled']) $trips[$inn][$container][$id]=$trip;
            }
        }
    } else {
        $directory=$directories[0];
        $scope=diadoc_incoming_invoice_updated_rules()
            && in_array('logist',workspace_current_role_codes(),true)
            && !array_intersect(['directory_senior_logist','superadmin'],workspace_current_role_codes())
            ? diadoc_rate_my_carriers($table) : diadoc_rate_carrier_scope($table);
        $actor=$scope===null ? null : (int)workspace_current_user()['id'];
        $index=[];
        foreach (carrier_inbox_trip_candidates((int)$table['id'],$directory,$all) as $trip) {
            $index[$trip['container']][]=$trip;
        }
        foreach ($containers as $inn=>$values) foreach ($values as $container) {
            foreach ($index[$container]??[] as $trip) {
                $carrierId=$trip['carrierId'];
                $carrierInn=$carrierId===null ? null : ($directory[0][$carrierId]['inn']??null);
                if ($carrierInn!==(string)$inn) {
                    $trip['carrierIssue']=$carrierInn===null ? 'carrier_unverified' : 'carrier_mismatch';
                    if ($scope!==null && ($carrierId===null || !isset($scope[$carrierId]) || ($trip['logistId'] && $trip['logistId']!==$actor))) {
                        $trip['row']=null;
                    }
                }
                unset($trip['logistId']);
                $trips[$inn][$container][]=$trip;
            }
        }
    }
    return $trips;
}

function diadoc_invoice_trip_evidence(array $reading,bool $terminal,array $trips): array {
    if (($reading['serviceReview']??'')==='revoked') return $reading;
    $hint=$reading['invoiceDateHint']??null;
    $resolve=static function(?string $container,?string $date,?string $until=null) use ($trips,$hint): array {
        $candidates=$container===null ? [] : ($trips[$container]??[]);
        $found=diadoc_invoice_trip_result($candidates,$date??$hint,$until,$date===null);
        if ($container===null && $found['state']!=='old_period') $found['state']='container_missing';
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
        $result=$resolve($line['container']??null,$day??$stated,$line['dateTo']??null);
        $reading[$group][$index]['tripResult']=$result;
        if (!$terminal && $group==='services' && $result['state']==='old_period'
            && ($line['source']??null)==='invoice' && ($line['type']??null)==='review'
            && ($line['container']??null)===null && ($line['fields']??null)===[] && empty($line['transportReference'])
            && count(diadoc_carrier_invoice_position_containers($line['label']??''))>1) {
            $kind=diadoc_carrier_service_mapping($line['label']);
            if ($kind['type']==='transport') {
                // Identify the service while retaining a single amount and the old-period result without a trip.
                $reading[$group][$index]=array_replace($reading[$group][$index],$kind);
            }
        }
    }
    return $terminal ? $reading : diadoc_carrier_empty_return_rates($reading);
}

function diadoc_invoice_service_recognized(array $line): bool {
    return is_int($line['amountMinor']??null) && ($line['amountMinor']===0 || !empty($line['fields']));
}

function diadoc_invoice_original_covers_services(array $reading): bool {
    $services=$reading['services']??[];
    $total=$reading['serviceInvoiceTotal']??null;
    if (($reading['source']??null)!=='invoice' || !$services || !is_int($total)) return false;
    foreach ($services as $line) {
        if (!diadoc_invoice_service_recognized($line)) return false;
        if ($line['amountMinor']===0) continue;
        $date=$line['date']??null;
        $historicalReference=!empty($line['transportReference']) && $date!==null && $date<CARRIER_INBOX_CUTOFF;
        if ($historicalReference) continue;
        $ambiguous=false;
        if ($date===null) diadoc_carrier_invoice_position_date($line['label']??'',$ambiguous);
        if ($ambiguous || !preg_match('/^[A-Z]{4}\d{7}$/D',$line['container']??'')
            || ($date===null && empty($reading['invoiceDateHint']))) return false;
    }
    return array_sum(array_column($services,'amountMinor'))===$total;
}

function diadoc_invoice_trip_matched_services(array $reading): array {
    $matched=$trips=[];
    if (($reading['serviceReview']??'')!=='revoked') foreach (['carrierRates','services'] as $group) {
        foreach ($reading[$group]??[] as $index=>$line) {
            if (($line['tripResult']['state']??null)!=='found' || !diadoc_invoice_service_recognized($line)) continue;
            $matched[$group][]=$index;
            $trips[$line['tripResult']['row']]=true;
        }
    }
    return ['serviceCount'=>count($matched['carrierRates']??[])+count($matched['services']??[]),
        'tripCount'=>count($trips),'rows'=>$matched];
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

function diadoc_invoice_trip_explicit_line(string $line,bool $serviceLine=false): array {
    $lines=carrier_inbox_text_trip_lines($line,$serviceLine);
    if (count($lines)===1 && $lines[0]['date']!==null &&
        preg_match('/\b'.DIADOC_INVOICE_TRIP_EXPLICIT_DATE.'/iu',$line,$date) &&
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

function diadoc_invoice_trip_xml_services(string $bytes): array {
    if ($bytes==='' || strlen($bytes)>DIADOC_PRESENTATION_XML_BYTES) return [];
    $invoice=diadoc_invoice_presentation_xml($bytes);
    if ($invoice===null || diadoc_rate_currency_xml($invoice)!==true) return [];
    if ($invoice->namespaceURI===DIADOC_COMMERCEML_NAMESPACE) {
        return array_map(static fn(array $item): array=>diadoc_carrier_invoice_described_service($item['label'],$item['amountMinor'])
            ?? diadoc_carrier_service_item($item['label'],$item['amountMinor'],null,null,'invoice'),diadoc_commerceml_invoice_items($invoice));
    }
    if ($invoice->localName!=='СодСч') return [];

    $xpath=new DOMXPath($invoice->ownerDocument);
    $totals=$xpath->query('.//*[local-name()="ВсегоОпл"]/@СтТовУчНалВсего',$invoice);
    $total=$totals->length===1 ? diadoc_invoice_register_minor($totals->item(0)->nodeValue) : null;
    if ($total===null) return [];

    $positions=$xpath->query('.//*[local-name()="СведТовЦенПок"]',$invoice);
    if ($positions->length>DIADOC_PRESENTATION_ROW_LIMIT) return [];
    $services=[];
    foreach ($positions as $position) {
        $label=trim($position->getAttribute('НаимТов'));
        $amount=diadoc_invoice_register_minor($position->getAttribute('СтТовУчНал'));
        if ($label==='' || $amount===null) return [];
        $explicit=diadoc_invoice_trip_explicit_line($label,true);
        $date=$explicit[0]['date']??null;
        if ($date!==null) {
            $label=preg_replace('/[\h,;]+'.DIADOC_INVOICE_TRIP_EXPLICIT_DATE.'\h*$/iuD','',$label)??$label;
        }
        $service=diadoc_carrier_invoice_described_service($label,$amount)
            ?? diadoc_carrier_service_item($label,$amount,null,null,'invoice');
        $service['date']??=$date;
        $services[]=$service;
    }
    return array_sum(array_column($services,'amountMinor'))===$total ? $services : [];
}

function diadoc_invoice_trip_file(array $file,bool $register,int $deadline,?int $expectedTotal=null,
    bool $verifiedCarrierLayout=false,bool $verifiedChasovskikhWorkbook=false): array {
    $bytes=$file['bytes'];
    $ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
    if (in_array($ext,['xls','xlsx'],true)) {
        $truncated=false;
        $book=$ext==='xlsx' ? diadoc_invoice_presentation_xlsx($bytes,$truncated)
            : (($workbook=diadoc_invoice_presentation_workbook_stream($bytes))===null ? [] : diadoc_invoice_presentation_xls($workbook,$truncated));
        if ($verifiedChasovskikhWorkbook) {
            $facts=$register && !$truncated && $ext==='xlsx' && $expectedTotal!==null
                ? diadoc_chasovskikh_workbook_facts($book,$expectedTotal) : null;
            $services=$facts['services']??[];
            return ['pairs'=>diadoc_invoice_trip_pairs($services),'complete'=>$facts!==null,'missing'=>0,
                'dateField'=>'Дата','undated'=>[],'structuredRows'=>true,'services'=>$services];
        }
        if ($register && !$truncated && $ext==='xlsx' && ($numbered=diadoc_numbered_workbook_facts($book))!==null
            && ($expectedTotal===null || $numbered['totalMinor']===$expectedTotal)) {
            return ['pairs'=>$numbered['pairs'],'complete'=>true,'missing'=>0,'dateField'=>'Дата и время подачи контейнера',
                'undated'=>[],'structuredRows'=>true,'services'=>$numbered['services']];
        }
        $services=$register && !$truncated ? diadoc_carrier_extended_workbook_services($book,$expectedTotal) : [];
        if (!$services && $register && !$truncated && $expectedTotal!==null
            && ($flatRate=diadoc_carrier_flat_rate_workbook($book,$expectedTotal))!==null) return $flatRate;
        if ($register && !$truncated && !$services && $expectedTotal===null) $services=diadoc_carrier_register_services($book);
        return diadoc_invoice_trip_workbook($book,$truncated)+['services'=>$services];
    }
    if ($ext==='xml') {
        if ($bytes==='' || strlen($bytes)>DIADOC_PRESENTATION_XML_BYTES) return ['pairs'=>[],'complete'=>false,'missing'=>0];
        $lines=carrier_inbox_xml($bytes,'diadoc_invoice_trip_explicit_line',
            static fn(string $label): array=>diadoc_invoice_trip_explicit_line($label,true))['lines']??[];
        $services=$register ? [] : diadoc_invoice_trip_xml_services($bytes);
        return ['pairs'=>diadoc_invoice_trip_pairs($lines),'complete'=>false,'missing'=>0,
            'undated'=>array_column(carrier_inbox_trip_lines($lines),'container'),
            'services'=>$services]+($services ? ['amountSource'=>'xml'] : []);
    }
    if (!in_array($ext,['pdf','jpg','jpeg','png','webp','tif','tiff'],true)) return ['pairs'=>[],'complete'=>false,'missing'=>0];
    $pdf=$bytes instanceof DiadocPdfReading ? $bytes : null;
    $path=$pdf ? null : tempnam(private_dir(),'diadoc-trip-reading-');
    if ($path===false) throw new RuntimeException('Cannot open a local copy of the Diadoc original');
    try {
        if (!$pdf && file_put_contents($path,$bytes)!==strlen($bytes)) throw new RuntimeException('Cannot read the complete original');
        $ocr=$ext!=='pdf';
        if ($pdf) {
            $text=$pdf->text('-layout',11);
            if (!preg_match('/[\p{L}\d]{4}/u',$text)) {
                $ocr=true;
                $text=$pdf->text('-ocr',3);
            }
        } elseif ($ocr) $text=workspace_carrier_register_tool('tesseract',[$path,'stdout','-l','rus+eng','--psm','6'],$deadline);
        else {
            $text=workspace_carrier_register_tool('pdftotext',['-layout','-l','11','-enc','UTF-8',$path,'-'],$deadline);
            if (!preg_match('/[\p{L}\d]{4}/u',$text)) {
                $ocr=true;
                $text=workspace_carrier_register_pdf_ocr($path,3,$deadline)??'';
            }
        }
        $incomplete=$ocr || substr_count($text,"\f")>10;
        if ($register && $ext==='pdf' && diadoc_referenced_pdf_register_filename($file['name'])!==null) {
            $services=[];
            if ($expectedTotal!==null) {
                if ($incomplete) throw new RuntimeException('Cannot read the linked PDF register text');
                $bbox=$pdf ? $pdf->text('-bbox',2) : workspace_carrier_register_tool('pdftotext',['-bbox','-l','2','-enc','UTF-8',$path,'-'],$deadline);
                if ($bbox==='') throw new RuntimeException('Cannot read the linked PDF register coordinates');
                $facts=diadoc_referenced_pdf_register_facts($file['name'],$text,$bbox);
                if ($facts!==null && $facts['totalMinor']===$expectedTotal) $services=$facts['services'];
            }
            return ['pairs'=>diadoc_invoice_trip_pairs($services),'complete'=>(bool)$services,'missing'=>0,
                'undated'=>[],'structuredRows'=>true,'services'=>$services,'dateField'=>'Дата вывоза'];
        }
        if ($register && !$incomplete && ($numbered=diadoc_package_numbered_pdf_register($text))!==null) {
            $services=$expectedTotal===null || $numbered['totalMinor']===$expectedTotal ? $numbered['services'] : [];
            return ['pairs'=>diadoc_invoice_trip_pairs($services),'complete'=>(bool)$services,'missing'=>0,
                'services'=>$services,'dateField'=>'Дата подачи'];
        }
        $services=$incomplete ? [] : ($register ? diadoc_carrier_pdf_register_services($text,$expectedTotal)
            : diadoc_carrier_invoice_services($text,$verifiedCarrierLayout));
        if (!$incomplete && !$register && !$services && hrtime(true)<$deadline) {
            $raw=$pdf ? $pdf->text('-raw',11) : workspace_carrier_register_tool('pdftotext',['-raw','-l','11','-enc','UTF-8',$path,'-'],$deadline);
            if (substr_count($raw,"\f")<=10) $services=diadoc_carrier_invoice_services($raw,$verifiedCarrierLayout);
        }
        return diadoc_invoice_trip_text_lines($text,$register,$incomplete)+['services'=>$services];
    } finally { if ($path!==null) @unlink($path); }
}

function diadoc_invoice_trip_extract(array $invoice,string $source,?string $inn,int $deadline,bool $verifiedCarrierLayout=false): array {
    $register=!in_array($source,['invoice','awaiting_register'],true);
    if ($register && ($invoice['box_id']??null)===MANUAL_INVOICE_BOX) {
        require_once __DIR__.'/WorkspaceManualInvoiceImport.php';
        $knownReading=manual_invoice_register_reading($invoice);
        if ($knownReading!==null) return $knownReading;
    }
    $file=null;
    $verifiedTotal=null;
    $verifiedChasovskikhWorkbook=false;
    if (!$register) $file=diadoc_separate_register_original($invoice,DIADOC_PRESENTATION_WORKBOOK_BYTES);
    elseif ($inn!==null) {
        [$record,$ambiguous]=diadoc_invoice_resolve_register($invoice,$inn);
        if (!$ambiguous && $record!==null && ($zip=diadoc_invoice_connection_open_archive($record))!==null) {
            try {
                $index=(int)$record['archive_member'];
                $member=diadoc_invoice_connection_members($record,$zip,DIADOC_PRESENTATION_WORKBOOK_BYTES)[$index]??null;
                if ($member && ($bytes=DiadocPdfIndex::member($zip,$index))!==false) {
                    $file=['name'=>$member[1],'bytes'=>$bytes];
                    $verified=$record['verified_total']??null;
                    if (is_string($verified) && ctype_digit($verified)) $verifiedTotal=(int)$verified;
                    $verifiedChasovskikhWorkbook=$inn===DIADOC_CHASOVSKIKH_REGISTER_INN
                        && ($record['register_scope']??null)==='package'
                        && (int)($record['chasovskikh_workbook_version']??0)===DIADOC_CHASOVSKIKH_REGISTER_VERSION;
                }
            } finally { $zip->close(); }
        }
    }
    $reading=$file===null ? ['pairs'=>[],'complete'=>false,'missing'=>0]
        : diadoc_invoice_trip_file($file,$register,$deadline,diadoc_invoice_register_meta_total($invoice)??$verifiedTotal,
            $verifiedCarrierLayout,$verifiedChasovskikhWorkbook);
    $services=$reading['services']??[];
    $undated=array_diff(array_unique($reading['undated']??[]),array_column($services,'transportReference'));
    if (empty($reading['structuredRows'])) $undated=array_diff($undated,array_column($reading['pairs'],'container'));
    $undated=array_values($undated);
    $state=$undated || ($reading['pairs'] && !$reading['complete']) ? 'partial' : ($reading['pairs'] ? 'ready' : 'empty');
    $result=['state'=>$state,'source'=>$register ? 'register' : 'invoice','pairs'=>$reading['pairs'],'undated'=>$undated,
        'missing'=>$reading['missing'],'dateField'=>$reading['dateField']??null,'services'=>$services]
        +(!$register && $services ? ['serviceInvoiceTotal'=>array_sum(array_column($services,'amountMinor'))] : []);
    if ($register && $verifiedTotal!==null && $services && array_sum(array_column($services,'amountMinor'))===$verifiedTotal) {
        $result['serviceInvoiceTotal']=$verifiedTotal;
        $result['registerTotalChecked']=true;
    }
    if (isset($reading['amountSource'])) $result['amountSource']=$reading['amountSource'];
    return $register ? diadoc_invoice_trip_check_register_total($invoice,$result,$deadline) : $result;
}

function diadoc_invoice_trip_complete_register_positions(array $reading): bool {
    if (($reading['state']??null)!=='ready' || empty($reading['pairs']) || !empty($reading['missing'])
        || !empty($reading['undated'])) return false;
    $coverage=[];
    foreach ($reading['pairs'] as $pair) {
        $container=$pair['container']??null;
        $date=$pair['date']??null;
        if (!is_string($container) || !preg_match('/^[A-Z]{4}\d{7}$/D',$container)
            || !is_string($date) || workspace_carrier_register_date($date)!==$date) return false;
        $key=$container.'|'.$date;
        if (isset($coverage[$key])) return false;
        $coverage[$key]=['transport'=>false,'supplement'=>false,'printed'=>false];
    }
    foreach ($reading['services']??[] as $line) {
        $container=$line['container']??null;
        $date=$line['date']??null;
        if (!is_string($container) || !is_string($date)) return false;
        $key=$container.'|'.$date;
        $group=match ($line['fields']??[]) {
            ['Y','CW','CX']=>'transport',
            ['DL','DM']=>'supplement',
            default=>null,
        };
        $printed=$line['registerTripTotalMinor']??null;
        $hasPrintedTotal=!in_array($printed,[null,''],true);
        if ($group===null || !isset($coverage[$key]) || $coverage[$key][$group]
            || ($line['sourceKind']??$line['source']??null)!=='register' || ($line['dateTo']??$date)!==$date
            || !empty($line['dateConflict'])
            || !is_int($line['amountMinor']??null) || $line['amountMinor']<=0) return false;
        // A declared single-service fare can carry its own redundant trip total.
        // A trip with supplements still requires the separate itemization checks.
        if ($hasPrintedTotal && ($group!=='transport' || ($line['label']??null)!=='Ставка за рейс'
            || $printed!==$line['amountMinor'])) return false;
        if (($hasPrintedTotal && $coverage[$key]['supplement'])
            || ($group==='supplement' && $coverage[$key]['printed'])) return false;
        if ($hasPrintedTotal) $coverage[$key]['printed']=true;
        $coverage[$key][$group]=true;
    }
    return !in_array(false,array_column($coverage,'transport'),true);
}

function diadoc_invoice_trip_check_register_total(array $invoice,array $reading,int $deadline): array {
    if (($reading['source']??null)!=='register' || !empty($reading['registerTotalChecked']) || hrtime(true)>=$deadline) return $reading;
    if (!array_filter($reading['services']??[],'diadoc_rate_registry_aggregate_line')
        && !diadoc_rate_registry_trip_totals($reading)
        && !diadoc_invoice_trip_complete_register_positions($reading)) return $reading;
    $file=diadoc_separate_register_original($invoice,DIADOC_PRESENTATION_WORKBOOK_BYTES);
    if ($file===null) return $reading;
    $original=diadoc_invoice_trip_file($file,false,$deadline);
    if (hrtime(true)>=$deadline) return $reading;
    $reading['registerTotalChecked']=true;
    if (!empty($original['services'])) {
        $reading['serviceInvoiceTotal']=array_sum(array_column($original['services'],'amountMinor'));
    }
    return $reading;
}

function diadoc_invoice_trip_log_failure(Throwable $error,?int $documentId=null): void {
    $code=$error instanceof PDOException ? ($error->errorInfo[0]??null) : null;
    $sqlState=is_string($code) && preg_match('/^[A-Z0-9]{5}$/D',$code) ? ' sqlstate='.$code : '';
    error_log(sprintf('DLTK Diadoc invoice sync document=%s exception=%s at=%s:%d%s',
        $documentId ?? 'batch',get_class($error),basename($error->getFile()),$error->getLine(),$sqlState));
}

function diadoc_invoice_trip_store_reading(int $id,array $row,string $source,int $version,string $encoded): void {
    wquery('INSERT INTO diadoc_invoice_trip_readings (invoice_id,invoice_archive_version,source_key,parser_version,reading,checked_at)
        VALUES (?,?,?,?,?,UTC_TIMESTAMP(6)) AS proposed ON DUPLICATE KEY UPDATE invoice_archive_version=proposed.invoice_archive_version,
        source_key=proposed.source_key,parser_version=proposed.parser_version,reading=proposed.reading,checked_at=proposed.checked_at',
        [$id,$row['archive_version'],$source,$version,$encoded]);
}

function diadoc_invoice_trip_reading_batch(int $limit=40,int $budget=23): array {
    $all=wquery(diadoc_invoice_catalog_query())->fetchAll();
    usort($all,static fn(array $left,array $right): int=>(int)$right['id']<=>(int)$left['id']);
    $table=wquery("SELECT id,slug FROM table_definitions WHERE slug='vyvoz'")->fetch();
    $outcome=['processed'=>0,'pairs'=>0,'currencyChecked'=>0,'errors'=>0];
    if (!$table) return $outcome;
    $table['id']=(int)$table['id'];
    $directories=diadoc_invoice_catalog_directories($table);
    $boxes=[]; $exclusions=diadoc_invoice_exclusions(); $invoices=[]; $requests=[];
    foreach ($all as $row) {
        [$party,$inn,,$state]=diadoc_invoice_catalog_decision($row,$directories,$boxes,$exclusions);
        if (!in_array($party,['carriers','terminals'],true)) continue;
        $invoices[(int)$row['id']]=[$row,$inn,$party,!empty($state['confirmedSignedSender'])];
    }
    diadoc_register_refresh_flags($invoices);
    foreach ($invoices as [$row,$inn]) {
        if (diadoc_register_needs_lookup($row) && ($lookup=diadoc_invoice_register_lookup($row,$inn))!==null) {
            $requests[]=$lookup;
        }
    }
    $matches=diadoc_invoice_register_matches($requests);
    $reviews=diadoc_package_register_reviews(array_column($invoices,0));
    $cached=diadoc_invoice_trip_readings(array_keys($invoices));
    $deadline=hrtime(true)+$budget*1_000_000_000;
    foreach ($invoices as $id=>[$row,$inn,$party,$confirmedSender]) {
        DiadocPdfIndex::checkpoint();
        if ($outcome['processed']+$outcome['currencyChecked']>=$limit || hrtime(true)>=$deadline) break;
        $source=diadoc_invoice_trip_source($row,$matches[$id]??[]);
        if ($source==='invoice' && isset($reviews[$id])) $source='awaiting_register';
        $path=diadoc_invoice_connection_archive_path($row);
        if ($path===null || !is_file($path)) continue;
        $signedCarrierLayout=$confirmedSender && $source==='invoice';
        $historical=!$signedCarrierLayout && $party==='carriers' && diadoc_historical_upd_candidate($row,$source);
        if (($historical || $signedCarrierLayout) && $row['archive_pending']) continue;
        $verifiedCarrierLayout=$signedCarrierLayout || ($party==='carriers' && $source==='invoice'
            && $row['document_type']==='Nonformalized' && !$row['revoked'] && !$row['archive_pending']
            && $inn!==null && $inn===$row['seller_inn']);
        $version=DIADOC_INVOICE_TRIP_READING_VERSION;
        if ($signedCarrierLayout) $version=DIADOC_SIGNED_CARRIER_TRIP_READING_VERSION;
        elseif ($historical) $version=DIADOC_HISTORICAL_UPD_READING_VERSION;
        elseif ($party==='carriers' && $row['document_type']==='XmlProformaInvoice' && in_array($source,['invoice','awaiting_register'],true)) {
            $version=DIADOC_INVOICE_XML_TRIP_READING_VERSION;
        }
        try {
            if (diadoc_rate_currency_marker($row)===false) {
                $currency=diadoc_rate_currency_original($row,$deadline);
                if (!DiadocPdfIndex::incomplete() && hrtime(true)<$deadline && diadoc_rate_store_currency_marker($row,$currency)) $outcome['currencyChecked']++;
            }
            if (hrtime(true)>=$deadline) break;
            $itemDeadline=min($deadline,hrtime(true)+8_000_000_000);
            $saved=$cached[$id]??null;
            if ($saved!==null && $saved['invoice_archive_version']===$row['archive_version'] && $saved['source_key']===$source
                && (int)$saved['parser_version']===$version) {
                if ($party!=='carriers') continue;
                $previous=json_decode($saved['reading'],true,32,JSON_THROW_ON_ERROR);
                $reading=diadoc_invoice_trip_check_register_total($row,$previous,$itemDeadline);
                if ($reading===$previous) continue;
            } else {
                $recentHistoricalReading=$historical && $saved!==null && $saved['invoice_archive_version']===$row['archive_version']
                    && $saved['source_key']===$source && (int)$saved['parser_version']===DIADOC_INVOICE_TRIP_READING_VERSION;
                if ($recentHistoricalReading) {
                    $reading=json_decode($saved['reading'],true,32,JSON_THROW_ON_ERROR);
                } else {
                    $reading=$party==='terminals' ? diadoc_terminal_service_reading($id,$directories,$itemDeadline)
                        : diadoc_invoice_trip_extract($row,$source,$inn,$itemDeadline,$verifiedCarrierLayout);
                }
                if ($historical && $reading!==null) {
                    if (hrtime(true)>=$itemDeadline) continue;
                    $proof=diadoc_historical_upd_read($row,$reading,$inn,$itemDeadline);
                    if ($proof!==null) $reading['historicalUpd']=$proof;
                }
            }
            if (DiadocPdfIndex::incomplete() || $reading===null || (hrtime(true)>=$itemDeadline && !$reading['pairs'] && !$reading['undated'])) continue;
            $encoded=wjson($reading);
        } catch (PDOException $error) {
            throw $error;
        } catch (Throwable $error) {
            if (DiadocPdfIndex::incomplete()) continue;
            diadoc_invoice_trip_log_failure($error,$id);
            $outcome['errors']++;
            continue;
        }
        $store=static fn()=>diadoc_invoice_trip_store_reading($id,$row,$source,$version,$encoded);
        if ($historical || $signedCarrierLayout) {
            $stored=workspace_transaction(static function() use ($id,$row,$store): bool {
                // The mirror locks documents before marking their message pending.
                if (!wquery('SELECT id FROM diadoc_documents WHERE id=? FOR SHARE',[$id])->fetchColumn()) return false;
                $current=wquery('SELECT archive_version,pending FROM diadoc_messages WHERE box_id=? AND message_id=? FOR SHARE',
                    [$row['box_id'],$row['message_id']])->fetch();
                if (!$current || $current['pending'] || $current['archive_version']!==$row['archive_version']) return false;
                $store();
                return true;
            });
            if (!$stored) continue;
        } else $store();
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
    return ['state'=>$details['status'],'source'=>$details['source'],'pairs'=>[],'undated'=>[],'services'=>$services,
        'serviceInvoiceTotal'=>$details['invoiceTotalMinor']??null,'serviceReview'=>$details['status']==='revoked' ? 'revoked' : null];
}
