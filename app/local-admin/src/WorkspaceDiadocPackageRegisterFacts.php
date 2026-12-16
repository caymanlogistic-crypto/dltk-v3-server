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
