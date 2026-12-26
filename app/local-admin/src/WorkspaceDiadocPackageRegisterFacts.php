<?php
declare(strict_types=1);

function diadoc_package_invoice_register_reference(string $text): ?array {
    $number=DIADOC_TRANSPORT_REGISTER_NUMBER;
    $date='\d{1,2}\.\d{1,2}\.\d{4}(?:(?=г\.)|(?![\p{L}\p{N}/-]|\.\d))';
    $pattern='~\b(?:по|согласно)\s+(?:прилагаемому\s+)?реестру\s+'
        .'(?:№\s*(?<number>'.$number.')(?![\p{L}\d/–—-]|\.\d)'
        .'(?:\s+(?<year>20\d{2})\s*г\.(?!\p{L})|(?=\h*(?:[,;.)]|\n|$)|\h+(?:за|от|по)\b))'
        .'|за\s+(?<day>'.$date.')|с\s+(?<from>'.$date.')\s+(?:по|до)\s+(?<to>'.$date.'))~iu';
    if (preg_match_all('~\bреестр(?:а|у|ом|е)?\b~iu',$text)!==1) return null;
    $prefix='~\b(?:по|согласно)\s+реестр[ау]\s+';
    $numbered=$prefix.'№\s*(?<number>[\p{L}\d][\p{L}\d./-]{0,79})\s+от\s+(?<date>'.$date.')~iu';
    if (preg_match($numbered,$text,$m)===1) {
        $day=diadoc_transport_numeric_date($m['date']);
        return $day===null ? null : ['number'=>mb_strtoupper($m['number']),'date'=>$day];
    }
    if (preg_match($pattern,$text,$m,PREG_UNMATCHED_AS_NULL)!==1) {
        if (preg_match($prefix.'от\s+(?<date>'.$date.')~iu',$text,$m)===1
            && ($day=diadoc_transport_numeric_date($m['date']))!==null) return ['date'=>$day];
        if (preg_match($prefix.'за\s+период\s+с\s+(?<from>'.$date.')\s*(?:г\.)?\s+по\s+(?<to>'.$date.')~iu',$text,$m)!==1) return null;
        $m+=['number'=>null,'day'=>null];
    }
    if ($m['number']!==null) return ['number'=>diadoc_transport_register_number($m['number']),'year'=>$m['year']];
    $from=diadoc_transport_numeric_date($m['day']??$m['from']);
    $to=diadoc_transport_numeric_date($m['day']??$m['to']);
    return $from!==null && $to!==null && $from<=$to ? ['from'=>$from,'to'=>$to] : null;
}

function diadoc_package_pdf_closing_register_matches(string $text,array $closing): bool {
    $number='[\p{L}\d][\p{L}\d./-]{0,79}';
    $money='\d{1,12}[.,]\d{2}';
    if (substr_count($text,"\f")>10 || diadoc_rate_currency_text($text)===false) return false;
    $text=preg_replace('/\R/u',"\n",$text)??'';
    if (preg_match_all('~^\h*Реестр\h*№\h*'.$number.'\h+от\h+(?<date>\d{2}\.\d{2}\.\d{4})'
            .'\h+к\h+УПД\h*\(акту\)\h*№\h*(?<number>'.$number.')'
            .'\h+(?<seller>[^\r\n]+)$~miu',
            $text,$headers,PREG_SET_ORDER)!==1
        || preg_match_all('~^\h*Заказчик\h*:\h*([^\r\n]+)$~miu',
            $text,$buyers)!==1
        || preg_match_all('~^\h*Товары\h+\(работы,\h*услуги\)\h+Кол-во\h+Цена\h+Сумма\h+Скидка\h+НДС\h+\d{1,2}%\h+Итого\h+с\h+НДС\h*\r?$'
            .'(?:\nДата\nприема\nИтого с НДС,\nRUB\nномер\nуслуги\nраскреп\nление\n\d{1,2} из \d{1,2}(?=\n))?'
            .'(?<items>.*?)^\h*(?<subtotal>'.$money.')\h+(?<discount>'.$money.')\h+(?<vat>'.$money.')\h+(?<total>'.$money.')\h*$'
            .'\R\h*Представитель\h+исполнителя(?=[_\h]|$)~muis',$text,$totals,PREG_SET_ORDER)!==1) return false;
    $header=$headers[0];
    $inn='~\bИНН\h*[:№]?\h*(\d{10}|\d{12})(?!\d)~iu';
    if (preg_match_all($inn,$header['seller'],$sellers)!==1 || $sellers[1][0]!==$closing['seller']
        || preg_match_all($inn,$buyers[1][0],$customer)!==1 || $customer[1][0]!==$closing['buyer']
        || mb_strtoupper($header['number'])!==mb_strtoupper($closing['number'])) return false;
    $date=diadoc_transport_numeric_date($header['date']);
    if ($date===null || $date>$closing['date']) return false;
    $summary=$totals[0];
    if (diadoc_invoice_register_minor($summary['subtotal'])!==$closing['total']
        || diadoc_invoice_register_minor($summary['total'])!==$closing['total']
        || diadoc_invoice_register_minor($summary['discount'])!==0) return false;
    $sum=0;
    $vat=0;
    $count=0;
    foreach (preg_split('/\R/u',$summary['items'])?:[] as $line) {
        if (trim($line)==='') continue;
        if (!preg_match('~^\h*(\d{1,3})\h+(?:[^\r\n]*?\h+)?('.$money.')\h+('.$money.')\h+('.$money.')\h+('.$money.')\h*$~u',
            $line,$item)
            || (int)$item[1]!==++$count) return false;
        $minor=diadoc_invoice_register_minor($item[5]);
        $itemVat=diadoc_invoice_register_minor($item[4]);
        if ($minor===null || $itemVat===null || $itemVat>$minor || diadoc_invoice_register_minor($item[2])!==$minor
            || diadoc_invoice_register_minor($item[3])!==0) return false;
        $sum+=$minor;
        $vat+=$itemVat;
    }
    return $count>0 && $sum===$closing['total'] && $vat===diadoc_invoice_register_minor($summary['vat']);
}

function diadoc_package_numbered_pdf_register(string $text): ?array {
    $number='[\p{L}\d][\p{L}\d./-]{0,79}';
    if (preg_match_all('~^\h*реестр\h+перевозок\h+№\h*('.$number.')\h+от\h+(\d{2}\.\d{2}\.\d{4})\h*\r?$~imu',
        $text,$headings,PREG_SET_ORDER)!==1
        || preg_match_all('~^\h*между\h+([^\r\n]+?)\h+и\h+([^\r\n]+)\h*\r?$~imu',$text,$parties,PREG_SET_ORDER)!==1) return null;
    $date=diadoc_transport_numeric_date($headings[0][2]);
    $seller=diadoc_transport_party_name($parties[0][1]);
    $buyer=diadoc_transport_party_name($parties[0][2]);
    if ($date===null || $seller==='' || $buyer==='' || $seller===$buyer) return null;

    $columnHeader=null;
    $columns=null;
    $services=$pairs=[];
    $sum=0;
    $subtotal=$payable=null;
    $money='(?:\d+|\d{1,3}(?:\h\d{3})+)(?:[,.]\d{1,2})?';
    foreach (preg_split('/\R/u',$text)?:[] as $line) {
        if (preg_match('/\bбазовая\h+км\h+за\b.*\bсумма\h+всего,/iu',$line)) {
            if ($columnHeader!==null) return null;
            $columnHeader=$line;
            continue;
        }
        if (preg_match('/^\h*№\h*п\/п\h+(?:ктк\h+)?№\h*ктк\h+дата\h+подачи\b/iu',$line)) {
            if ($columns!==null || $columnHeader===null) return null;
            $columns=diadoc_package_numbered_pdf_register_columns($columnHeader,$line);
            if ($columns===null) return null;
            continue;
        }
        if ($columns===null) continue;
        if (preg_match('/\bитого,\h*руб\.\h+('.$money.')\h*$/iuD',$line,$total)) {
            if ($subtotal!==null || !$services) return null;
            $subtotal=diadoc_invoice_register_minor($total[1]);
            continue;
        }
        if (preg_match('/\bвсего\h+к\h+оплате,\h*руб\.\h+('.$money.')\h*$/iuD',$line,$total)) {
            if ($payable!==null || $subtotal===null) return null;
            $payable=diadoc_invoice_register_minor($total[1]);
            continue;
        }
        if (!preg_match('/^\h*\d+[ \t]{2,}/u',mb_substr($line,0,$columns['container']))) continue;
        if ($subtotal!==null || !preg_match('/^\h*(\d+)\h+\d{2}\h+([A-Z]{4}\d{7})\h+(\d{2}\.\d{2}\.\d{4})(?=\h)/u',$line,$row)
            || (int)$row[1]!==count($services)+1) return null;
        $serviceDate=diadoc_transport_numeric_date($row[3]);
        $key=$row[2].'/'.$serviceDate;
        if ($serviceDate===null || $serviceDate>$date || isset($pairs[$key])) return null;
        $base=trim(mb_substr($line,$columns['base'],$columns['mileage']-$columns['base']));
        $amount=trim(mb_substr($line,$columns['total']));
        if (!preg_match('/^'.$money.'$/uD',$base) || !preg_match('/^'.$money.'$/uD',$amount)) return null;
        $minor=diadoc_invoice_register_minor($amount);
        if ($minor===null || $minor===0 || $minor!==diadoc_invoice_register_minor($base)) return null;
        foreach ($columns['charges'] as [$start,$end]) {
            $charge=trim(mb_substr($line,$start,$end-$start));
            if ($charge!=='' && (!preg_match('/^'.$money.'$/uD',$charge) || diadoc_invoice_register_minor($charge)!==0)) return null;
        }
        $pairs[$key]=true;
        $services[]=diadoc_carrier_service_item('Ставка за рейс',$minor,$row[2],$serviceDate,'register')
            +['registerTripTotalMinor'=>$minor];
        $sum+=$minor;
    }
    if (!$services || $subtotal!==$sum || $payable!==$sum) return null;
    return ['number'=>mb_strtoupper($headings[0][1]),'date'=>$date,'totalMinor'=>$sum,'rows'=>count($services),
        'containers'=>array_values(array_unique(array_column($services,'container'))),'seller'=>$seller,'buyer'=>$buyer,'services'=>$services];
}

function diadoc_package_numbered_pdf_register_columns(string $header,string $labels): ?array {
    $container=mb_stripos($labels,'№ КТК');
    $base=mb_stripos($header,'Базовая');
    $mileage=mb_stripos($header,'Км за');
    if ($mileage===false) return null;
    $mileageCharge=mb_stripos($header,'Сумма',$mileage+5);
    $idleHours=mb_stripos($header,'Простой,');
    $idleCharge=mb_stripos($labels,'простой,');
    $overload=mb_stripos($labels,'Перегруз, т');
    $overloadCharge=mb_stripos($labels,'тоннаж,');
    $otherCharge=mb_stripos($labels,'расходы,');
    $note=mb_stripos($labels,'Примечание');
    $total=mb_stripos($header,'Сумма всего,');
    $positions=[$container,$base,$mileage,$mileageCharge,$idleHours,$idleCharge,$overload,$overloadCharge,$otherCharge,$note,$total];
    if (in_array(false,$positions,true)) return null;
    $sorted=$positions;
    sort($sorted);
    if ($positions!==$sorted || count(array_unique($positions))!==count($positions)) return null;

    return ['container'=>$container,'base'=>$base-2,'mileage'=>$mileage-1,'total'=>$total-2,
        'charges'=>[[$mileageCharge-2,$idleHours-1],[$idleCharge-2,$overload-1],
            [$overloadCharge-2,$otherCharge-1],[$otherCharge-1,$note-1]]];
}

function diadoc_package_pdf_register_facts(string $text): ?array {
    $title='~^\h*реестр\h+(?:с\h+(?<first>\d{1,2})\h+по\h+)?(?<day>\d{1,2})\h+'
        .'(?<month>[а-яё]+)\h+(?<year>20\d{2})(?:\h*г\.?)?\h*$~imu';
    if (preg_match_all($title,$text,$titles,PREG_SET_ORDER|PREG_UNMATCHED_AS_NULL)!==1) return null;
    $m=$titles[0];
    $common=['written_month'=>$m['month'],'numeric_month'=>'','year'=>$m['year']];
    $from=diadoc_invoice_reference_date(['day'=>$m['first']??$m['day']]+$common);
    $to=diadoc_invoice_reference_date(['day'=>$m['day']]+$common);
    if ($from===null || $to===null || $from>$to) return null;

    $rows=0;
    $sum=0;
    $column=null;
    $total=null;
    foreach (preg_split('/\R/u',$text)?:[] as $line) {
        $position=mb_stripos($line,'Сумма за рейс');
        if ($position!==false && mb_stripos($line,'Комментарии',$position)!==false) $column=$position;
        if ($column===null) continue;
        if (preg_match('/^\h*(\d{1,2}\.\d{1,2}\.\d{4})\h+/u',$line,$m)) {
            $date=diadoc_transport_numeric_date($m[1]);
            $amount=trim(mb_substr($line,$column,17));
            if ($total!==null || $date===null || $date<$from || $date>$to || count(carrier_inbox_text_trip_lines($line))!==1
                || !preg_match('/^\d[\d \x{00a0}]*(?:[,.]\d{1,2})?$/uD',$amount)) return null;
            $minor=diadoc_invoice_register_minor($amount);
            if ($minor===null || $minor===0) return null;
            $sum+=$minor;
            $rows++;
        } elseif ($rows && preg_match('/^\h*(?:итого\h*:?\h*)?(\d[\d \x{00a0}]*(?:[,.]\d{1,2})?)\h*$/iuD',$line,$m)) {
            if ($total!==null) return null;
            $total=diadoc_invoice_register_minor($m[1]);
        }
    }
    return $rows>0 && $total===$sum ? ['from'=>$from,'to'=>$to,'totalMinor'=>$sum,'rows'=>$rows] : null;
}

function diadoc_package_workbook_register_facts(array $book): ?array {
    $sheets=array_values(array_filter($book,static fn(array $sheet): bool=>!empty($sheet['rows'])));
    if (count($sheets)!==1) return null;
    $number=null;
    $year=null;
    $container=null;
    $amount=null;
    $sum=0;
    $total=null;
    $rows=0;
    foreach ($sheets[0]['rows'] as $cells) {
        $cells=array_map('trim',$cells);
        if (!array_filter($cells,static fn(string $cell): bool=>$cell!=='')) continue;
        if (preg_match('~^реестр\s*№\s*('.DIADOC_TRANSPORT_REGISTER_NUMBER.')\s+(20\d{2})\s*г\.?$~iuD',$cells[0]??'',$m)) {
            if ($number!==null) return null;
            $number=diadoc_transport_register_number($m[1]);
            $year=$m[2];
        }
        if ($container===null) {
            $labels=array_map('mb_strtolower',$cells);
            $containers=array_keys($labels,'контейнер',true);
            $amounts=array_keys(array_intersect($labels,['ставка, руб','итоговая сумма','сумма, руб']));
            if (count($containers)===1 && count($amounts)===1) [$container,$amount]=[$containers[0],$amounts[0]];
            continue;
        }
        if ($total!==null) return null;
        $minor=diadoc_invoice_register_minor($cells[$amount]??null);
        if ($minor===null) return null;
        if (in_array('итого',array_map('mb_strtolower',$cells),true)) $total=$minor;
        else {
            $id=workspace_carrier_register_container($cells[$container]??'');
            if (!preg_match('/^[A-Z]{4}\d{7}$/D',$id) || $minor===0) return null;
            $sum+=$minor;
            $rows++;
        }
    }
    return $number!==null && $rows>0 && $total===$sum ? ['number'=>$number,'year'=>$year,'totalMinor'=>$sum,'rows'=>$rows] : null;
}

function diadoc_period_register_range(string $text): ?array {
    $period='/^\h*реестр(?:\h+соверш[её]нных\h+перевозок\h+за\h+период)?\h+с\h+(\d{2}\.\d{2}\.\d{4})\h+по\h+(\d{2}\.\d{2}\.\d{4})\h*$/imu';
    if (preg_match_all($period,$text,$dates)!==1) return null;
    $from=diadoc_transport_numeric_date($dates[1][0]);
    $to=diadoc_transport_numeric_date($dates[2][0]);
    return $from!==null && $to!==null && $from<=$to ? ['from'=>$from,'to'=>$to] : null;
}

function diadoc_package_period_register_facts(string $text,int $total): ?array {
    $period=diadoc_period_register_range($text);
    if ($period===null || !($lines=diadoc_carrier_period_register_services($text,$total,$period))) return null;
    return $period+['totalMinor'=>$total,'rows'=>count($lines),'containers'=>array_column($lines,'container')];
}

function diadoc_package_dated_workbook_facts(array $book,int $total): ?array {
    $reference=null;
    foreach ($book as $sheet) {
        foreach (array_slice($sheet['rows'],0,12) as $cells) {
            foreach ($cells as $cell) {
                if (!preg_match('~^\h*реестр(?:\h+перевозок)?(?:\h+№\h*(?<number>[\p{L}\d][\p{L}\d./-]{0,79}))?'
                    .'\h+от\h+(?<date>\d{2}\.\d{2}\.\d{4})(?:\h*г\.?)?\h*$~iuD',(string)$cell,$match,PREG_UNMATCHED_AS_NULL)) continue;
                $date=diadoc_transport_numeric_date($match['date']);
                if ($reference!==null || $date===null) return null;
                $reference=['date'=>$date];
                if ($match['number']!==null) $reference['number']=mb_strtoupper($match['number']);
            }
        }
    }
    if ($reference===null) return null;
    $services=diadoc_carrier_extended_workbook_services($book,$total);
    if (!$services || in_array(null,array_column($services,'date'),true)) return null;
    $rows=diadoc_invoice_trip_pairs($services);
    return $rows ? $reference+['totalMinor'=>$total,'rows'=>count($rows),'containers'=>array_column($rows,'container')] : null;
}
