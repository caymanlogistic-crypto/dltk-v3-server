<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTerminalInvoiceImport.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceCatalog.php';

function terminal_invoice_service_mapping(string $service,string $inn,?string $article=null): ?array {
    $name=mb_strtolower(str_replace('ё','е',$service));
    $name=trim(preg_replace('/[^\p{L}\p{N}]+/u',' ',$name)??'');
    if (preg_match('/^хранени[ея]\b.*\bконтейнер/u',$name)) {
        return ['field'=>'BF','label'=>'Хранен','operation'=>null];
    }
    if (str_starts_with($name,'оформление заявки платный слот') || $name==='платный слот') {
        return ['field'=>'DO','label'=>'Платный слот','operation'=>'paid-slot'];
    }
    if (preg_match('/\bнескольк\p{L}* товарн\p{L}* парти\p{L}*\b.*\bв одном транспортном средстве\b/u',$name)
        || ($inn==='5030092745' && $article==='3.4.2' && str_starts_with($name,'комплекс услуг свх за вторую и последующие тп')
            && str_contains($name,'в одном транспортном средстве'))) {
        return ['field'=>'BI','label'=>'Несколько товарных партий в одном транспортном средстве','operation'=>'parties'];
    }
    if (str_starts_with($name,'комплексная услуга по приему ') && str_contains($name,'по железной дороге')) {
        if (str_contains($name,'в составе контейнерного поезда')) return ['field'=>'BK','label'=>'Контейнерный поезд','operation'=>'train','displayField'=>'CO'];
        if (str_contains($name,'повагонной отправки')) return ['field'=>'BK','label'=>'Повагонная отправка','operation'=>'wagon','displayField'=>'CP'];
        return ['field'=>'BK','label'=>'ТО','operation'=>null];
    }
    return null;
}

function terminal_invoice_recognition_pdf(string $text,string $inn): array {
    $text=preg_replace('/\R/u',"\n",$text)??$text;
    $items=[];
    foreach (terminal_invoice_import_position_evidence(['','application/pdf',$text]) as $position) {
        if (!preg_match('/^\h*\d{1,4}[.)]?\h+(.+?)\h+([\d.,]+)\h+(\p{L}+\.?)\h+([\d\h]+[.,]\d{2})\h+([\d\h]+[.,]\d{2})\h*$/mu',
            $position['text'],$row,PREG_OFFSET_CAPTURE)) continue;
        $description=$row[1][0].' '.substr($position['text'],$row[0][1]+strlen($row[0][0]));
        $description=trim(preg_replace('/\s+/u',' ',$description)??'');
        $unitMinor=workspace_trip_amount_minor($row[4][0]);
        if ($unitMinor===null || workspace_trip_amount_minor($row[5][0])!==$position['amount']) continue;
        preg_match_all('/(?<![\p{L}\d])[A-ZА-Я]{4}[\h-]*\d{7}(?![\p{L}\d])/ui',$description,$matches);
        $containers=array_values(array_unique(array_filter(array_map('terminal_invoice_container',$matches[0]))));
        $serviceDate=preg_match_all('/\bдата\h+(?:услуги|оказания)\h*:?\h*(\d{2}\.\d{2}\.\d{4})(?!\d)/iu',$description,$dates)===1
            ? terminal_invoice_date($dates[1][0]) : null;
        $items[]=['article'=>null,'service'=>$description,'container'=>count($containers)===1 ? $containers[0] : null,
            'serviceFrom'=>$serviceDate,'serviceTo'=>$serviceDate,'quantity'=>str_replace(',','.',$row[2][0]),'unit'=>$row[3][0],
            'unitMinor'=>$unitMinor,'unitIncludesVat'=>true,'actualMinor'=>$position['amount'],
            'mapping'=>terminal_invoice_service_mapping($description,$inn)];
    }
    return $items;
}

function terminal_invoice_recognition_xml(string $bytes,string $inn): ?array {
    $document=new DOMDocument();
    if (!@$document->loadXML($bytes,LIBXML_NONET) || $document->doctype) return null;
    $xp=new DOMXPath($document);
    $headers=$xp->query('//*[local-name()="СодСч" or local-name()="СвСчФакт"]');
    $totals=$xp->query('//*[local-name()="ВсегоОпл"]/@СтТовУчНалВсего');
    if ($headers->length!==1 || $totals->length!==1) return null;
    $sellers=$xp->query('//*[local-name()="СвПрод"]//@ИННЮЛ | //*[local-name()="СвПрод"]//@ИННФЛ');
    $buyers=$xp->query('//*[local-name()="СвПокуп"]//@ИННЮЛ | //*[local-name()="СвПокуп"]//@ИННФЛ');
    $codes=$xp->query('//*[local-name()="КодОКВ"]/text() | //@КодОКВ | //@КодВал');
    if ($sellers->length!==1 || $sellers->item(0)->nodeValue!==$inn || $buyers->length!==1 || !$codes->length) return null;
    foreach ($codes as $code) if (!in_array(trim($code->nodeValue),['643','RUB'],true)) return null;
    $items=[];
    foreach ($xp->query('//*[local-name()="СведТовЦенПок" or local-name()="СведТов"]') as $element) {
        $name=$element->getAttribute('НаимТов');
        $unitMinor=workspace_trip_amount_minor($element->getAttribute('ЦенаТов'));
        $amount=workspace_trip_amount_minor($element->getAttribute('СтТовУчНал'));
        if ($name==='' || $amount===null) return null;
        $items[]=['article'=>null,'service'=>$name,'container'=>null,'serviceFrom'=>null,'serviceTo'=>null,
            'quantity'=>$element->getAttribute('КолТов'),'unit'=>$element->getAttribute('НаимЕдИзм'),
            'unitMinor'=>$unitMinor,'unitIncludesVat'=>false,'actualMinor'=>$amount,'mapping'=>terminal_invoice_service_mapping($name,$inn)];
    }
    $total=workspace_trip_amount_minor($totals->item(0)->nodeValue);
    return $total===null ? null : ['totalMinor'=>$total,'buyerInn'=>$buyers->item(0)->nodeValue,'items'=>$items];
}

function terminal_invoice_recognition_registry(string $text,string $inn,string $buyerInn,int $amount): ?array {
    $text=preg_replace('/\R/u',"\n",$text)??$text;
    if (!preg_match('/^\h*реестр\h+от\h+\d{2}\.\d{2}\.\d{4}\h*$/miu',$text)
        || !preg_match('/^\h*заказчик\h*:.*\bИНН\h+'.preg_quote($buyerInn,'/').'(?!\d)/miu',$text)
        || !preg_match('/^\h*тип\h+сч[её]та\h*:/miu',$text)
        || !str_contains($text,'Артикул') || !str_contains($text,'Оказана')) return null;
    $dated='\d{2}\.\d{2}\.\d{4}';
    $money='\d[\d\h]*[.,]\d{2}';
    $article='\d{1,2}(?:\.\d{1,2}){2,4}\.?';
    $tails='\h+(?<from>'.$dated.')(?:\h+(?<to>'.$dated.'))?\h+(?<qty>\d+(?:[.,]\d+)?)\h+(?<rate>'.$money.')'
        .'\h+(?<vat>\d{1,3})\h+(?<amount>'.$money.')\h*$';
    $names=[];
    $totals=[];
    $rows=[];
    foreach (preg_split('/\R/u',$text)?:[] as $line) {
        if (preg_match('/^\h*итого\h*:?\h+('.$money.')\h*$/iuD',$line,$total)) {
            $totals[]=workspace_trip_amount_minor($total[1]);
        }
        if (preg_match('/^\h*('.$article.')\h+(.+?)\h+(?:\d+\h+){1,3}'.$money.'\h+\d{1,3}\h+'.$money.'\h*$/uD',$line,$summary)) {
            $code=rtrim($summary[1],'.');
            $name=trim(preg_replace('/\s+/u',' ',$summary[2])??'');
            $name=trim(preg_replace('/(?:\s+\((?:20|40|45|DRY)\))+$/iu','',$name)??'');
            $names[$code][$name]=true;
        }
        if (preg_match('/^\h*([A-ZА-Я]{4}\d{7})\h+/iu',$line,$container) && terminal_invoice_container($container[1])!=='') {
            if (!preg_match('/(?<=\s)(?<article>'.$article.')(?=\h)(?<description>.*?)'.$tails.'/uD',$line,$m)) return null;
            $from=terminal_invoice_date($m['from']);
            $to=terminal_invoice_date($m['to']?:$m['from']);
            $rate=workspace_trip_amount_minor($m['rate']);
            $minor=workspace_trip_amount_minor($m['amount']);
            $qty=str_replace(',','.',$m['qty']);
            if ($from===null || $to===null || $from>$to || $rate===null || $minor===null
                || (int)round($rate*(float)$qty)!==$minor) return null;
            $rows[]=['article'=>rtrim($m['article'],'.'),'container'=>terminal_invoice_container($container[1]),
                'serviceFrom'=>$from,'serviceTo'=>$to,'quantity'=>$qty,'unit'=>null,'unitMinor'=>$rate,'unitIncludesVat'=>true,
                'vatPercent'=>(int)$m['vat'],'actualMinor'=>$minor];
            if (count($rows)>TERMINAL_INVOICE_LINE_LIMIT) return null;
        }
    }
    if (!$rows || !$totals || array_unique($totals)!==[$amount] || array_sum(array_column($rows,'actualMinor'))!==$amount) return null;
    foreach ($rows as &$row) {
        $possible=$names[$row['article']]??[];
        $row['service']=count($possible)===1 ? array_key_first($possible) : null;
        $row['mapping']=$row['service']===null ? null : terminal_invoice_service_mapping($row['service'],$inn,$row['article']);
    }
    unset($row);
    return $rows;
}

function terminal_invoice_recognition_document(int $id,?int $deadline=null,?array $directories=null): array {
    $deadline??=hrtime(true)+8_000_000_000;
    $invoice=wquery(diadoc_invoice_catalog_query(true).' AND d.id=?',[$id])->fetch();
    if (!$invoice) throw new ApiError('terminal_recognition_invoice','Распознанный входящий счёт не найден.',404);
    if ($directories===null) {
        $table=wquery("SELECT id,slug FROM table_definitions WHERE slug='vyvoz'")->fetch();
        if (!$table) throw new ApiError('terminal_recognition_party','Справочник терминалов недоступен.',503);
        $table['id']=(int)$table['id'];
        $directories=diadoc_invoice_catalog_directories($table);
    }
    $boxes=[];
    [$party,$inn]=diadoc_invoice_catalog_decision($invoice,$directories,$boxes,diadoc_invoice_exclusions());
    if ($party!=='terminals' || $inn===null) throw new ApiError('terminal_recognition_party','Счёт не относится к подтверждённому терминалу.',409);
    $original=diadoc_separate_register_original($invoice,TERMINAL_INVOICE_FILE_LIMIT);
    if ($original===null) throw new ApiError('terminal_recognition_source','Оригинал счёта недоступен.',404);
    $text='';
    if (str_starts_with($original['bytes'],'%PDF-')) {
        $text=terminal_invoice_import_text($original['bytes'],'application/pdf',$deadline);
        $text=preg_replace('/\R/u',"\n",$text)??$text;
        $facts=diadoc_original_invoice_text($text);
        $total=diadoc_invoice_payable_total($text);
        $buyer='/^\h*(?:покупатель|заказчик)\b(?:(?!^\h*(?:основание|№\h+товары)).)*?\bИНН\h*[:№]?\h*(\d{10}|\d{12})(?!\d)/msiu';
        $main=$facts['sellers']===[$inn] && $total!==null && preg_match($buyer,mb_substr($text,0,5000),$buyerInn)
            ? ['totalMinor'=>$total,'buyerInn'=>$buyerInn[1],'items'=>terminal_invoice_recognition_pdf($text,$inn)] : null;
    } else $main=terminal_invoice_recognition_xml($original['bytes'],$inn);
    if (hrtime(true)>=$deadline) throw new ApiError('terminal_recognition_timeout','Распознавание займёт больше времени.',503);
    if ($main===null) throw new ApiError('terminal_recognition_header','Реквизиты счёта требуют проверки оригинала.',409);

    [$register,$ambiguous]=diadoc_invoice_resolve_register($invoice,$inn);
    $items=null;
    if ($register!==null && ($zip=diadoc_invoice_connection_open_archive($register))!==null) {
        try {
            $member=(int)$register['archive_member'];
            $eligible=diadoc_invoice_connection_members($register,$zip,TERMINAL_INVOICE_FILE_LIMIT)[$member]??null;
            $bytes=$eligible!==null ? $zip->getFromIndex($member) : false;
            if (is_string($bytes) && str_starts_with($bytes,'%PDF-')) {
                $items=terminal_invoice_recognition_registry(terminal_invoice_import_text($bytes,'application/pdf',$deadline),$inn,$main['buyerInn'],$main['totalMinor']);
            }
        } finally { $zip->close(); }
    }
    if (hrtime(true)>=$deadline) throw new ApiError('terminal_recognition_timeout','Распознавание займёт больше времени.',503);
    $completeInvoice=$main['items']!==[] && count($main['items'])<=TERMINAL_INVOICE_LINE_LIMIT
        && array_sum(array_column($main['items'],'actualMinor'))===$main['totalMinor'];
    $lines=$items??($completeInvoice ? $main['items'] : []);
    foreach ($lines as &$line) {
        $line['issues']=[];
        if ($line['mapping']===null) $line['issues'][]='service_unmapped';
        if ($line['container']===null) $line['issues'][]='container_missing';
        if ($line['serviceFrom']===null) $line['issues'][]='service_date_missing';
        if (($line['mapping']['field']??null)==='BK' && $line['mapping']['operation']===null) $line['issues'][]='operation_unspecified';
    }
    unset($line);
    $status=$lines===[] || $ambiguous || ($register!==null && $items===null) || array_filter($lines,static fn(array $line): bool=>$line['issues']!==[])
        ? 'review' : 'recognized';
    if (!empty($invoice['revoked'])) {
        $status='revoked';
        foreach ($lines as &$line) $line['mapping']=null;
        unset($line);
        foreach ($main['items'] as &$item) $item['mapping']=null;
        unset($item);
    }
    return ['document'=>$id,'status'=>$status,'source'=>$items!==null ? 'registry' : 'invoice',
        'invoiceTitle'=>$invoice['title'],'invoiceTotalMinor'=>$main['totalMinor'],'invoiceItems'=>$completeInvoice ? $main['items'] : [],
        'registryStatus'=>$ambiguous ? 'ambiguous' : ($register===null ? 'absent' : ($items===null ? 'review' : 'verified')),
        'lines'=>$lines];
}
