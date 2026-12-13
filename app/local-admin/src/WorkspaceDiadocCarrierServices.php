<?php
declare(strict_types=1);

function diadoc_carrier_service_mapping(string $label): array {
    $name=mb_strtolower(trim($label));
    if (preg_match('/^(?:сверхнормативный\s+)?простой(?:\s+(?:контейнера|автомобиля|транспортного средства))?$/uD',$name)) {
        return ['type'=>'idle','fields'=>['DL','DM']];
    }
    if (preg_match('/^(?:перевес(?:\s+контейнера)?|простой\s*(?:\+|и)\s*перевес)$/uD',$name)) {
        return ['type'=>'overweight','fields'=>['DL','DM']];
    }
    if (preg_match('/^(?:автоперевозка|автодоставка|доставка в пределах мкад|(?:авто)?транспортные услуги|услуги по перевозке|ставка(?:,\s*руб)? за рейс|ставка,\s*руб)\b/u',$name)
        && !preg_match('/\b(?:реестр\p{L}*|просто[йя]|перевес\p{L}*|перепробег\p{L}*|тоннаж\p{L}*|доплат\p{L}*|'
            .'дополнительн\p{L}*\s+услуг\p{L}*|платн\p{L}*\s+дорог\p{L}*|переадресаци\p{L}*|'
            .'хранени\p{L}*|погрузк\p{L}*|разгрузк\p{L}*|экспедировани\p{L}*|комисси\p{L}*)\b/u',$name)
        && !preg_match('/\b(?:включая|в\s+том\s+числе)\s+(?!ндс\b)\p{L}/u',$name)) {
        return ['type'=>'transport','fields'=>['Y','CW','CX']];
    }
    return ['type'=>'review','fields'=>[]];
}

function diadoc_carrier_service_item(string $label,int $amount,?string $container,?string $date,string $source): array {
    $mapping=diadoc_carrier_service_mapping($label);
    return ['label'=>$label,'amountMinor'=>$amount,'container'=>$container,'date'=>$date,'source'=>$source]+$mapping;
}

function diadoc_carrier_invoice_services(string $text): array {
    $text=preg_replace('/\R/u',"\n",$text)??$text;
    if (preg_match_all('/^\h*№\h+(?:товары|наименование)[^\n]*\bцена\b[^\n]*\bсумма\b[^\n]*$/imu',
        $text,$headers,PREG_OFFSET_CAPTURE)!==1) return [];
    [$header,$offset]=$headers[0][0];
    $tail=substr($text,$offset+strlen($header));
    $body=preg_split('/^\h*итого\h*:/imu',$tail,2);
    $total=diadoc_invoice_payable_total($tail);
    if (count($body)!==2 || $total===null || $total===0) return [];
    $positions=preg_split('/\n(?=\h*\d{1,3}\h+\p{L})/u',$body[0])?:[];
    array_shift($positions);
    $money='\d+(?:\h\d{3})*[,.]\d{2}';
    $services=[];
    $sum=0;
    foreach ($positions as $index=>$position) {
        $line=trim(preg_replace('/\s+/u',' ',$position)??$position);
        if (!preg_match('/^(\d+) (?<label>.+?) \d+(?:[,.]\d{1,3})? (?:шт\.?|рейс|услуга|час|ч\.?) '
            .$money.' (?<amount>'.$money.')$/iuD',$line,$m) || (int)$m[1]!==$index+1) return [];
        $amount=diadoc_invoice_register_minor($m['amount']);
        if ($amount===null) return [];
        $containers=carrier_inbox_trip_lines(carrier_inbox_text_trip_lines($m['label']));
        $container=count($containers)===1 ? $containers[0]['container'] : null;
        $label=$container===null ? $m['label'] : trim(str_ireplace($container,'',$m['label'])," ;,.");
        $services[]=diadoc_carrier_service_item($label,$amount,$container,null,'invoice');
        $sum+=$amount;
    }
    return $sum===$total ? $services : [];
}

function diadoc_carrier_register_services(array $book): array {
    if (diadoc_package_workbook_register_facts($book)===null) return [];
    $sheets=array_values(array_filter($book,static fn(array $sheet): bool=>!empty($sheet['rows'])));
    $services=[];
    $columns=null;
    foreach ($sheets[0]['rows'] as $cells) {
        if ($columns===null) {
            $labels=array_map(static fn(string $label): string=>mb_strtolower(trim($label)),$cells);
            $keys=[];
            foreach (['дата','контейнер','ставка, руб'] as $label) {
                $keys[]=array_search($label,$labels,true);
            }
            if (!in_array(false,$keys,true)) $columns=$keys;
            continue;
        }
        if (in_array('итого',array_map(static fn(string $value): string=>mb_strtolower(trim($value)),$cells),true)) break;
        [$dateColumn,$containerColumn,$amountColumn]=$columns;
        $container=workspace_carrier_register_container($cells[$containerColumn]??'');
        $amount=diadoc_invoice_register_minor($cells[$amountColumn]??null);
        if ($amount===null || !preg_match('/^[A-Z]{4}\d{7}$/D',$container)) continue;
        $date=workspace_carrier_register_date($cells[$dateColumn]??null);
        $services[]=diadoc_carrier_service_item('Ставка, руб',$amount,$container,$date,'register');
    }
    return $services;
}

function diadoc_carrier_pdf_register_services(string $text): array {
    if (diadoc_package_pdf_register_facts($text)===null) return diadoc_carrier_city_register_services($text);
    $baseColumn=$totalColumn=$idleHeading=$idleColumn=null;
    $services=[];
    foreach (preg_split('/\R/u',$text)?:[] as $line) {
        $base=mb_stripos($line,'Ставка за');
        $total=mb_stripos($line,'Сумма за рейс');
        $idle=mb_stripos($line,'Сверхнорм.прос');
        if ($base!==false && $baseColumn===null) $baseColumn=$base;
        if ($total!==false && $totalColumn===null) $totalColumn=$total;
        if ($idle!==false && $idleHeading===null) $idleHeading=$idle;
        if ($idleHeading!==null && $idleColumn===null && ($rub=mb_stripos($line,'руб.',$idleHeading))!==false
            && $rub-$idleHeading<=12 && $rub>=1) $idleColumn=$rub-1;
        if ($baseColumn===null || $totalColumn===null || !preg_match('/^\h*\d{1,2}\.\d{1,2}\.\d{4}\h+/u',$line)) continue;
        $pairs=carrier_inbox_trip_lines(carrier_inbox_text_trip_lines($line));
        if (count($pairs)!==1 || $pairs[0]['date']===null) return [];
        ['container'=>$id,'date'=>$date]=$pairs[0];
        $base=diadoc_invoice_register_minor(trim(mb_substr($line,$baseColumn,11)));
        $total=diadoc_invoice_register_minor(trim(mb_substr($line,$totalColumn,17)));
        $idleText=$idleColumn===null ? '' : trim(mb_substr($line,$idleColumn,6));
        $idle=$idleText==='' ? 0 : diadoc_invoice_register_minor($idleText);
        if ($base===null || $total===null || $idle===null || $base+$idle>$total) return [];
        $services[]=diadoc_carrier_service_item('Ставка за рейс',$base,$id,$date,'register');
        if ($idle>0) $services[]=diadoc_carrier_service_item('Простой',$idle,$id,$date,'register');
        if ($total>$base+$idle) {
            $services[]=diadoc_carrier_service_item('Доплаты без денежной разбивки',$total-$base-$idle,$id,$date,'register');
        }
    }
    return $services;
}

function diadoc_carrier_city_register_services(string $text): array {
    $total=diadoc_invoice_register_total($text);
    if ($total===null || !preg_match('/^\h*реестр\h+к\h+сч[её]ту\b/imu',$text) || !preg_match('/^\h*пределах\h*$/imu',$text)) return [];
    $labels=['Доставка в'=>'Доставка в пределах МКАД','простоя (руб)'=>'Простой','пробега за'=>'Пробег за МКАД',
        'адресов (руб)'=>'Дополнительные адреса'];
    $columns=[];
    $services=[];
    $summed=0;
    foreach (preg_split('/\R/u',$text)?:[] as $line) {
        foreach ($labels as $label=>$service) {
            if (mb_strtolower(trim($line))===mb_strtolower($label)) $columns[$service]=mb_stripos($line,$label);
        }
        $row=carrier_inbox_trip_lines(carrier_inbox_text_trip_lines($line));
        if (!preg_match('/^\h*\d{1,2}\.\d{1,2}\.\d{2,4}\h+/u',$line)) continue;
        if (count($columns)!==count($labels) || count($row)!==1 || $row[0]['date']===null) return [];
        if (!preg_match('/(\d+[,.]\d{1,2})\h*$/uD',$line,$lineEnd)) return [];
        $rowTotal=diadoc_invoice_register_minor($lineEnd[1]);
        if ($rowTotal===null || $rowTotal===0) return [];
        ['container'=>$id,'date'=>$date]=$row[0];
        $mapped=0;
        foreach ($columns as $label=>$column) {
            $cellText=trim(mb_substr($line,max(0,$column-3),13));
            if (!preg_match('/^(?:0|\d+[,.]\d{1,2})$/D',$cellText)) return [];
            $amount=diadoc_invoice_register_minor($cellText);
            if ($amount===null) return [];
            if ($amount===0) continue;
            $services[]=diadoc_carrier_service_item($label,$amount,$id,$date,'register');
            $mapped+=$amount;
        }
        if ($mapped>$rowTotal) return [];
        if ($mapped<$rowTotal) $services[]=diadoc_carrier_service_item('Доплаты без денежной разбивки',$rowTotal-$mapped,$id,$date,'register');
        $summed+=$rowTotal;
    }
    return $total===$summed ? $services : [];
}
