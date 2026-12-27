<?php
declare(strict_types=1);

require_once __DIR__.'/WorkspaceTerminalInvoiceImport.php';
require_once __DIR__.'/WorkspaceDiadocInvoiceCatalog.php';
require_once __DIR__.'/WorkspaceTerminalInvoiceWorkbook.php';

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
        if (preg_match('/\bповагонной отправк[ие]\b/u',$name)) return ['field'=>'BK','label'=>'Повагонная отправка','operation'=>'wagon','displayField'=>'CP'];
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
    $sellers=$xp->query('//*[local-name()="СвПрод"]//@*[local-name()="ИННЮЛ" or local-name()="ИННФЛ"][not(ancestor::*[local-name()="БанкРекв" or local-name()="СвБанк" or local-name()="Bank" or local-name()="BankDetails"])]');
    $buyers=$xp->query('//*[local-name()="СвПокуп"]//@*[local-name()="ИННЮЛ" or local-name()="ИННФЛ"][not(ancestor::*[local-name()="БанкРекв" or local-name()="СвБанк" or local-name()="Bank" or local-name()="BankDetails"])]');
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
    $nameColumn=$quantityColumn=null;
    $lines=preg_split('/\R/u',$text)?:[];
    foreach ($lines as $index=>$line) {
        if (preg_match('/^Артикул\h+Кол-/u',$line)) $quantityColumn=mb_strpos($line,'Кол-');
        if (preg_match('/^\h+Описание услуги\h*$/iuD',$line)) $nameColumn=mb_stripos($line,'Описание услуги');
        if (preg_match('/^\h*итого\h*:?\h+('.$money.')\h*$/iuD',$line,$total)) {
            $totals[]=workspace_trip_amount_minor($total[1]);
        }
        if (preg_match('/^\h*('.$article.')\h+(.+?)\h+(?:\d+\h+){1,3}'.$money.'\h+\d{1,3}\h+'.$money.'\h*$/uD',
            $line,$summary,PREG_OFFSET_CAPTURE)) {
            $code=rtrim($summary[1][0],'.');
            $name=trim(preg_replace('/\s+/u',' ',$summary[2][0])??'');
            if ($nameColumn!==null && $quantityColumn!==null && $summary[2][1]>=$quantityColumn-4
                && ctype_digit($name) && isset($lines[$index-1])) {
                $previous=$lines[$index-1];
                $wrapped=trim(mb_substr($previous,$nameColumn));
                if (trim(mb_substr($previous,0,$nameColumn))==='' && preg_match('/^\p{L}.{8,}$/uD',$wrapped)) {
                    $name=trim(preg_replace('/\s+/u',' ',$wrapped)??'');
                }
            }
            $name=trim(preg_replace('/(?:\s+\((?:20|40|45|DRY)\))+$/iu','',$name)??'');
            $names[$code][$name]=$name;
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
        $row['service']=count($possible)===1 ? reset($possible) : null;
        $row['mapping']=$row['service']===null ? null : terminal_invoice_service_mapping($row['service'],$inn,$row['article']);
    }
    unset($row);
    return $rows;
}

function terminal_invoice_pdf_parties(string $text,string $inn): ?array {
    $text=preg_replace('/\R/u',"\n",$text)??$text;
    $facts=diadoc_original_invoice_text($text);
    $total=diadoc_invoice_payable_total($text);
    if ($total===null && $inn==='5009089644'
        && preg_match_all('/^\h*Итого с НДС\h*:\h*([\d\h]+[.,]\d{2})\h*$/miu',$text,$amount)===1) {
        $total=diadoc_invoice_register_minor($amount[1][0]);
    }
    $buyer='/^\h*(?:покупатель|заказчик)\b(?:(?!^\h*(?:основание|№\h+товары)).)*?\bИНН\h*[:№]?\h*(\d{10}|\d{12})(?!\d)/msiu';
    return $facts['sellers']===[$inn] && $total!==null && preg_match($buyer,mb_substr($text,0,5000),$buyerInn)
        ? ['totalMinor'=>$total,'buyerInn'=>$buyerInn[1]] : null;
}

function terminal_invoice_registry_workbook_keys(array $book,string $inn,string $buyerInn,int $total): ?array {
    $keys=null;
    foreach ($book as $sheet) {
        $header=null;
        $buyer=false;
        $register=false;
        $footer=false;
        $rows=[];
        foreach ($sheet['rows'] as $cells) {
            $first=(string)($cells[0]??'');
            if (preg_match('/^\h*реестр\h+от\h+\d{2}\.\d{2}\.\d{4}\h*$/iuD',$first)) $register=true;
            if (preg_match('/^\h*заказчик\h*:.*\bИНН\h+'.preg_quote($buyerInn,'/').'(?!\d)/iu',$first)) $buyer=true;
            if ($header===null) {
                $c=diadoc_carrier_workbook_columns(diadoc_carrier_workbook_header($cells),[
                    'container'=>['номер контейнера'],'article'=>['артикул услуги'],'service'=>['описание услуги'],
                    'date'=>['оказана'],'qty'=>['кол-во'],'rate'=>['цена, руб'],'vat'=>['ставка ндс, %'],'amount'=>['сумма, руб'],
                ]);
                if (count($c)===8) $header=$c;
                continue;
            }
            $container=terminal_invoice_container((string)($cells[$header['container']]??''));
            if ($container==='') {
                $values=array_filter(diadoc_carrier_workbook_header($cells),static fn(string $value): bool=>$value!=='');
                if (!$values) continue;
                $label=$values[$header['vat']]??null;
                $amount=$values[$header['amount']]??null;
                if ($footer || !$rows || $label!=='итого'
                    || array_diff_key($values,array_flip([$header['vat'],$header['amount']]))
                    || ($amount!==null && workspace_trip_amount_minor($amount)!==$total)) return null;
                $footer=true;
                continue;
            }
            if ($footer) return null;
            $article=rtrim(trim((string)($cells[$header['article']]??'')),'.');
            $service=(string)($cells[$header['service']]??'');
            $date=terminal_invoice_date((string)($cells[$header['date']]??''));
            $qty=str_replace(',','.',(string)($cells[$header['qty']]??''));
            $rate=workspace_trip_amount_minor($cells[$header['rate']]??null);
            $amount=workspace_trip_amount_minor($cells[$header['amount']]??null);
            $vat=(string)($cells[$header['vat']]??'');
            $mapping=terminal_invoice_service_mapping($service,$inn,$article);
            if ($date===null || $rate===null || $amount===null || !ctype_digit($vat) || $mapping===null
                || diadoc_carrier_workbook_quantity_minor($qty,$rate)!==$amount) return null;
            $rows[]=['container'=>$container,'article'=>$article,'serviceFrom'=>$date,'serviceTo'=>$date,'quantity'=>$qty,
                'unitMinor'=>$rate,'actualMinor'=>$amount,'vatPercent'=>(int)$vat,'mapping'=>$mapping,'service'=>$service];
        }
        if ($header===null) continue;
        if ($keys!==null || !$register || !$buyer || !$rows || array_sum(array_column($rows,'actualMinor'))!==$total) return null;
        $keys=terminal_invoice_registry_comparison_keys($rows);
    }
    return $keys;
}

function terminal_invoice_registry_comparison_keys(array $rows): ?array {
    $keys=[];
    foreach ($rows as $row) {
        if ($row['mapping']===null || $row['serviceFrom']!==$row['serviceTo']
            || !preg_match('/^(\d{1,8})(?:[,.](\d{1,3}))?$/D',$row['quantity'],$quantity)) return null;
        $milli=(int)$quantity[1]*1000+(int)str_pad($quantity[2]??'',3,'0');
        $service=trim(preg_replace('/\s+/u',' ',mb_strtolower($row['service']))??'');
        $service=preg_replace('/(?:\s*\((?:20|40|45|dry)\))+$/iu','',$service)??$service;
        $keys[]=wjson([$row['container'],$row['article'],$row['serviceFrom'],$milli,
            $row['unitMinor'],$row['actualMinor'],$row['vatPercent'],$row['mapping'],$service]);
    }
    sort($keys,SORT_STRING);
    return $keys ?: null;
}

function diadoc_terminal_pdf_text(string|DiadocPdfReading $bytes,string $mime,int $deadline): string {
    return $bytes instanceof DiadocPdfReading ? $bytes->text('-table',25)
        : terminal_invoice_import_text($bytes,$mime,$deadline);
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
    if (diadoc_invoice_is_pdf($original['bytes'])) {
        $text=diadoc_terminal_pdf_text($original['bytes'],'application/pdf',$deadline);
        $header=terminal_invoice_pdf_parties($text,$inn);
        if ($header===null && $inn==='5009089644') {
            $raw=diadoc_register_pdf_text($original['bytes'],'-raw',1,$deadline);
            $header=terminal_invoice_pdf_parties($raw,$inn);
        }
        $main=$header===null ? null : $header+['items'=>terminal_invoice_recognition_pdf($text,$inn)];
    } else $main=terminal_invoice_recognition_xml($original['bytes'],$inn);
    if (hrtime(true)>=$deadline) throw new ApiError('terminal_recognition_timeout','Распознавание займёт больше времени.',503);
    if ($main===null) throw new ApiError('terminal_recognition_header','Реквизиты счёта требуют проверки оригинала.',409);

    [$register,$ambiguous]=diadoc_invoice_resolve_register($invoice,$inn);
    $items=$register['terminalWorkbookItems']??null;
    if ($items===null && $register!==null && ($zip=diadoc_invoice_connection_open_archive($register))!==null) {
        try {
            $member=(int)$register['archive_member'];
            $eligible=diadoc_invoice_connection_members($register,$zip,TERMINAL_INVOICE_FILE_LIMIT)[$member]??null;
            $bytes=$eligible!==null ? DiadocPdfIndex::member($zip,$member) : false;
            if ($bytes!==false && diadoc_invoice_is_pdf($bytes)) {
                $items=terminal_invoice_recognition_registry(diadoc_terminal_pdf_text($bytes,'application/pdf',$deadline),$inn,$main['buyerInn'],$main['totalMinor']);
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
