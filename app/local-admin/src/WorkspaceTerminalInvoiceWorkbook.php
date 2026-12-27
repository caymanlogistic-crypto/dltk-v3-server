<?php
declare(strict_types=1);

function terminal_invoice_linked_workbook(array $invoice,ZipArchive $zip,string $registerId,array $upd,
    string $inn,?int $total,int $deadline): ?array {
    $info=$upd['DocumentInfo'];
    $number=trim((string)($info['DocumentNumber']??''));
    $date=terminal_invoice_date($info['DocumentDate']??null);
    if ($total===null || $total<=0 || $number==='' || $date===null
        || strtolower(pathinfo((string)($upd['FileName']??''),PATHINFO_EXTENSION))!=='xml'
        || diadoc_original_invoice_metadata_sellers($info)!==[$inn]) return null;

    $files=[];
    foreach (['invoice'=>[$invoice['entity_id'],'pdf'],'upd'=>[integration_diadoc_id($upd['EntityId']),'xml'],'register'=>[$registerId,'xlsx']]
        as $kind=>[$entity,$type]) {
        $roots=array_filter(diadoc_invoice_connection_members(['entity_id'=>$entity]+$invoice,$zip,TERMINAL_INVOICE_FILE_LIMIT),
            static fn(array $member): bool=>$member[2]);
        if (count($roots)!==1) return null;
        $member=array_key_first($roots);
        // The archived name of a formal XML can be shortened before the extension.
        if ($kind!=='upd' && strtolower(pathinfo($roots[$member][1],PATHINFO_EXTENSION))!==$type) return null;
        $files[$kind]=DiadocPdfIndex::member($zip,$member);
        if ($files[$kind]===false || ($kind!=='invoice' && !is_string($files[$kind]))) return null;
    }
    if (!diadoc_invoice_is_pdf($files['invoice'])) return null;
    $xml=terminal_invoice_recognition_xml($files['upd'],$inn);
    if ($xml===null || $xml['totalMinor']!==$total
        || array_sum(array_column($xml['items'],'actualMinor'))!==$total) return null;

    $truncated=false;
    $sheets=diadoc_invoice_presentation_xlsx($files['register'],$truncated);
    if ($truncated || count($sheets)!==1) return null;
    $rows=$sheets[0]['rows'];
    $items=$inn==='5009089644' ? terminal_invoice_tetris_workbook($rows,$number,$date,$xml)
        : terminal_invoice_lubertsy_workbook($rows,$number,$date,$xml);
    if ($items===null || hrtime(true)>=$deadline) return null;

    $pdf=diadoc_register_pdf_text($files['invoice'],'-raw',1,$deadline);
    $header=terminal_invoice_pdf_parties($pdf,$inn);
    if (hrtime(true)>=$deadline || $header===null || $header['buyerInn']!==$xml['buyerInn']
        || $header['totalMinor']!==$total || diadoc_rate_currency_text($pdf)!==true) return null;
    return ['archive_member'=>$member,'terminalWorkbookItems'=>$items];
}

function terminal_invoice_tetris_workbook(array $rows,string $number,string $date,array $upd): ?array {
    $heading=$grid=$summary=$registryNumber=$vatPercent=null;
    $seller=$buyer=false;
    foreach ($rows as $index=>$cells) {
        $values=diadoc_carrier_workbook_header($cells);
        if (preg_match('/^Реестр\h+№\h*(\d+)\h+от\h+(\d{2}\.\d{2}\.\d{4})\h+к УПД \(акту\) №\h*(\S+)$/iuD',
            (string)($cells[0]??''),$match) && terminal_invoice_date($match[2])===$date && $match[3]===$number) {
            $heading=$index;
            $registryNumber=$match[1];
            $seller=preg_match('/\bИНН\h+5009089644(?!\d)/u',(string)($cells[7]??''))===1;
        }
        if (($values[0]??null)==='заказчик:') {
            $buyer=preg_match('/\bИНН\h+'.preg_quote($upd['buyerInn'],'/').'(?!\d)/u',(string)($cells[2]??''))===1;
        }
        if (($values[1]??null)==='№ контейнера' && ($values[11]??null)==='крановые операции'
            && ($values[15]??null)==='хранение груженых контейнеров' && ($values[33]??null)==='мониторинг'
            && ($values[36]??null)==='итого без ндс, rub') $grid=$index;
        if (($values[1]??null)==='товары (работы, услуги)' && ($values[7]??null)==='сумма'
            && ($values[8]??null)==='скидка' && preg_match('/^ндс (\d{1,2})%$/D',$values[9]??'',$vat)
            && ($values[10]??null)==='итого с ндс') {
            $summary=$index;
            $vatPercent=(int)$vat[1];
        }
    }
    if (!$seller || !$buyer || $heading===null || $grid===null || $summary===null || $grid<=$heading || $summary<=$grid+2
        || ($rows[$grid+1][6]??null)!=='приема' || ($rows[$grid+1][8]??null)!=='выдачи контейнера'
        || ($rows[$grid+1][9]??null)!=='начала расчета' || ($rows[$grid+1][10]??null)!=='окончания расчета'
        || ($rows[$grid+1][11]??null)!=='по приему' || ($rows[$grid+1][12]??null)!=='по выдаче'
        || array_intersect_key(diadoc_carrier_workbook_header($rows[$grid+2]??[]),[21=>true,25=>true,29=>true])
            !==[21=>'сумма, rub',25=>'сумма, rub',29=>'сумма, rub']) return null;

    $expected=[];
    foreach ($upd['items'] as $item) {
        if (!preg_match('/^(3\.6|1\.2\.1|2\.2\.1)\h+.+\bсогласно\h+реестру\h+№\h*'.preg_quote($registryNumber,'/')
            .'\h+от\h+(\d{2}\.\d{2}\.\d{4})(?!\d)/iu',$item['service'],$match)
            || terminal_invoice_date($match[2])!==$date || isset($expected[$match[1]])) return null;
        $expected[$match[1]]=$item;
    }
    $details=[];
    $seen=[];
    foreach ($rows as $index=>$cells) {
        if ($index<=$grid+2 || $index>=$summary || (!isset($cells[0]) && !isset($cells[1]))) continue;
        $container=terminal_invoice_container($cells[1]??null);
        if ($container==='' || isset($seen[$container])) return null;
        $seen[$container]=true;
        $charges=terminal_invoice_tetris_charges($cells,$date);
        if ($charges===null) return null;
        foreach ($charges as [$code,$from,$to,$net]) {
            $gross=$net+intdiv($net*$vatPercent+50,100);
            $details[$code][]=[$container,$from,$to,$net,$gross];
        }
    }
    if (!$details || array_diff_key($details,$expected)) return null;
    $netTotal=0;
    $result=[];
    $footer=false;
    foreach ($rows as $index=>$cells) {
        if ($index<=$summary || !isset($cells[10])) continue;
        $amount=workspace_trip_amount_minor($cells[10]);
        if (!isset($cells[0]) && !isset($cells[1])) {
            if ($footer || $amount!==$upd['totalMinor'] || workspace_trip_amount_minor($cells[7]??null)!==$netTotal) return null;
            $footer=true;
            continue;
        }
        if ($footer || !preg_match('/^(3\.6|1\.2\.1|2\.2\.1)\h+(.+)$/uD',(string)($cells[1]??''),$match)) return null;
        [$label,$code,$name]=$match;
        $item=$expected[$code]??null;
        $rowNet=workspace_trip_amount_minor($cells[7]??null);
        $vat=workspace_trip_amount_minor($cells[9]??null);
        $breakdown=$details[$code]??[];
        if ($item===null || !$breakdown || $rowNet===null || $vat===null
            || array_sum(array_column($breakdown,3))!==$rowNet || array_sum(array_column($breakdown,4))!==$amount || $amount!==$rowNet+$vat
            || workspace_trip_amount_minor($cells[8]??null)!==0 || $amount!==$item['actualMinor']
            || !str_starts_with($item['service'],$label.' ')) return null;
        unset($expected[$code]);
        $netTotal+=$rowNet;
        foreach ($breakdown as [$container,$from,$to,,$gross]) {
            $result[]=terminal_invoice_workbook_item($name,'5009089644',$container,$from,$to,$gross,$code);
            if (count($result)>TERMINAL_INVOICE_LINE_LIMIT) return null;
        }
    }
    return $footer && !$expected && $result && array_sum(array_column($result,'actualMinor'))===$upd['totalMinor'] ? $result : null;
}

function terminal_invoice_tetris_charges(array $cells,string $date): ?array {
    $paid=[];
    foreach ([11,12,21,25,29,33] as $column) {
        $minor=diadoc_invoice_register_minor($cells[$column]??'0');
        if ($minor===null || $minor>999_999_999_999) return null;
        $paid[$column]=$minor;
    }
    if (workspace_trip_amount_minor($cells[36]??null)!==array_sum($paid)) return null;
    $items=[];
    foreach ([['1.2.1',6,6,$paid[11]],['1.2.1',8,8,$paid[12]],['2.2.1',9,10,$paid[21]+$paid[25]+$paid[29]],
        ['3.6',null,null,$paid[33]]] as [$code,$begin,$end,$net]) {
        if ($net===0) continue;
        $from=$begin===null ? null : terminal_invoice_workbook_date($cells[$begin]??null);
        $to=$end===null ? null : terminal_invoice_workbook_date($cells[$end]??null);
        if ($begin!==null && ($from===null || $to===null || $from>$to || $to>$date)) return null;
        $items[]=[$code,$from,$to,$net];
    }
    return $items;
}

function terminal_invoice_lubertsy_workbook(array $rows,string $number,string $date,array $upd): ?array {
    foreach ($rows as $header=>$cells) {
        $values=diadoc_carrier_workbook_header($cells);
        if (($values[0]??null)==='номер контейнера' && ($values[4]??null)==='дата закрытия таможенного транзита (размещение на свх)'
            && ($values[6]??null)==='дата выпуска груза в свободное обращение'
            && preg_match('/^услуга \(ндс \d{1,2}% в том числе\), руб$/uD',$values[18]??'')) break;
        $header=null;
    }
    if (!isset($header) || !preg_match('/^Приложение к УПД №\h*(\S+)\h+от\h+(\d{2}\.\d{2}\.\d{4})$/iuD',
        (string)($rows[$header-1][2]??''),$match) || $match[1]!==$number || terminal_invoice_date($match[2])!==$date
        || !str_starts_with(mb_strtolower((string)($rows[$header+1][18]??'')),'ставка за хранение груженого контейнера')) return null;
    if (count($upd['items'])!==1 || !str_starts_with(mb_strtolower($upd['items'][0]['service']),'хранение ')) return null;
    preg_match_all('/(?<![\p{L}\d])[A-Z]{4}\d{7}(?![\p{L}\d])/u',$upd['items'][0]['service'],$containers);
    $expected=array_fill_keys($containers[0],true);
    if (!$expected || count($expected)!==count($containers[0])) return null;

    $items=[];
    $footer=false;
    foreach ($rows as $index=>$cells) {
        if ($index<=$header+1) continue;
        $amount=workspace_trip_amount_minor($cells[18]??null);
        if (!isset($cells[0])) {
            if ($footer || count($cells)!==1 || $amount!==$upd['totalMinor']) return null;
            $footer=true;
            continue;
        }
        $container=terminal_invoice_container($cells[0]);
        $from=terminal_invoice_workbook_date($cells[4]??null);
        $to=terminal_invoice_workbook_date($cells[6]??null);
        if ($footer || !isset($expected[$container]) || $from===null || $to===null || $from>$to || $to>$date
            || $amount===null || $amount<=0 || count($items)>=TERMINAL_INVOICE_LINE_LIMIT) return null;
        unset($expected[$container]);
        $items[]=terminal_invoice_workbook_item('Хранение груженого контейнера','7731179571',$container,$from,$to,$amount);
    }
    return $footer && !$expected && $items && array_sum(array_column($items,'actualMinor'))===$upd['totalMinor'] ? $items : null;
}

function terminal_invoice_workbook_date(mixed $value): ?string {
    return is_string($value) && preg_match('/^(\d{2}\.\d{2}\.\d{4}) \d{2}:\d{2}(?::\d{2})?$/D',$value,$date)
        ? terminal_invoice_date($date[1]) : terminal_invoice_date($value);
}

function terminal_invoice_workbook_item(string $service,string $inn,string $container,?string $from,?string $to,
    int $amount,?string $article=null): array {
    return ['article'=>$article,'service'=>$service,'container'=>$container,'serviceFrom'=>$from,'serviceTo'=>$to,
        'quantity'=>'1','unit'=>null,'unitMinor'=>$amount,'unitIncludesVat'=>true,'actualMinor'=>$amount,
        'mapping'=>terminal_invoice_service_mapping($service,$inn,$article)];
}
