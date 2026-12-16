<?php
declare(strict_types=1);

const DIADOC_TRANSPORT_REGISTER_NUMBER='[0-9]+(?:\h*[а-яё])?';

function diadoc_transport_register_number(string $number): string {
    return mb_strtoupper(preg_replace('/\h+/u','',$number)??'');
}

function diadoc_transport_party_name(string $name): string {
    $name=mb_strtolower($name);
    $name=preg_replace('/^общество\s+с\s+ограниченной\s+ответственностью\s+/u','ооо ',$name)??$name;
    $name=preg_replace('/^индивидуальный\s+предприниматель\s+/u','ип ',$name)??$name;
    return preg_replace('/[^\p{L}\p{N}]+/u','',str_replace('ё','е',$name))??'';
}

function diadoc_transport_invoice_period(string $text): ?array {
    $date='\d{1,2}\.\d{1,2}\.\d{4}';
    $prefix='(?:согласно|по)\s+(?:прилагаемого\s+)?реестр[ау]\s*№\s*(?<number>'.DIADOC_TRANSPORT_REGISTER_NUMBER.')\s+за\s+период\s+с\s+';
    if (preg_match_all('~'.$prefix.'(?<from>'.$date.')\s+(?:по|до)\s+(?<to>'.$date.')~iu',$text,$ranges,PREG_SET_ORDER)===1) {
        $from=diadoc_transport_numeric_date($ranges[0]['from']);
        $to=diadoc_transport_numeric_date($ranges[0]['to']);
    } elseif (preg_match_all('~'.$prefix.'(?<fromDay>\d{1,2})(?:\s+(?<fromMonth>[а-яё]+)(?:\s+(?<fromYear>\d{4}))?)?'
        .'\s+(?:по|до)\s+(?<toDay>\d{1,2})\s+(?<toMonth>[а-яё]+)\s+(?<toYear>\d{4})\b~iu',$text,$ranges,PREG_SET_ORDER)===1) {
        $match=$ranges[0];
        $to=diadoc_invoice_reference_date(['day'=>$match['toDay'],'numeric_month'=>'','written_month'=>$match['toMonth'],'year'=>$match['toYear']]);
        $from=diadoc_invoice_reference_date(['day'=>$match['fromDay'],'numeric_month'=>'',
            'written_month'=>$match['fromMonth']?:$match['toMonth'],'year'=>$match['fromYear']?:$match['toYear']]);
    } else return null;
    return $from!==null && $to!==null && $from<=$to
        ? ['registerNumber'=>diadoc_transport_register_number($ranges[0]['number']),'from'=>$from,'to'=>$to] : null;
}

function diadoc_transport_numeric_date(string $value): ?string {
    if (!preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/D',$value,$fields)) return null;
    return diadoc_invoice_reference_date(['day'=>$fields[1],'numeric_month'=>$fields[2],'year'=>$fields[3]]);
}

function diadoc_transport_invoice_party(string $text,string $label): string {
    if (!preg_match('~(?:^|\n)\h*'.$label.'\s*(?:\([а-яё]+\)\s*)?:?\s*(?<name>[^,]{1,180}),\s*ИНН\b~iu',$text,$match)) return '';
    return diadoc_transport_party_name($match['name']);
}

function diadoc_transport_invoice_facts(string $text): ?array {
    $text=str_replace("\u{00a0}",' ',$text);
    $references=diadoc_invoice_printed_references($text);
    $period=diadoc_transport_invoice_period($text);
    $total=diadoc_invoice_payable_total($text);
    $facts=diadoc_original_invoice_text($text);
    $seller=diadoc_transport_invoice_party($text,'поставщик');
    $buyer=diadoc_transport_invoice_party($text,'покупатель');
    if ($facts['contrary'] || count($references)!==1 || count($facts['sellers'])!==1 || $period===null || $total===null || $seller==='' || $buyer==='') return null;
    // A second register reference elsewhere in the invoice requires a breakdown by a person.
    if (preg_match_all('~\bреестр(?:а|у|ом|е)?(?:\s+перевозок)?\s*№\s*'.DIADOC_TRANSPORT_REGISTER_NUMBER.'~iu',$text)!==1) return null;
    $reference=reset($references);
    return $period+['invoiceNumber'=>$reference['number'],'invoiceDate'=>$reference['date'],'seller'=>$seller,
        'buyer'=>$buyer,'sellerInn'=>$facts['sellers'][0],'totalMinor'=>$total];
}

function diadoc_numbered_register_invoice_facts(string $text): ?array {
    $text=str_replace("\u{00a0}",' ',$text);
    $references=diadoc_invoice_printed_references($text);
    $reference=diadoc_package_invoice_register_reference($text);
    $sellers=diadoc_original_invoice_text($text);
    $seller=diadoc_transport_invoice_party($text,'поставщик');
    $buyer=diadoc_transport_invoice_party($text,'покупатель');
    $total=diadoc_invoice_payable_total($text);
    if ($sellers['contrary'] || count($sellers['sellers'])!==1 || count($references)!==1
        || !isset($reference['number']) || !array_key_exists('year',$reference)
        || $seller==='' || $buyer==='' || $total===null || $total===0) return null;
    $invoice=reset($references);
    if ($reference['year']!==null && $reference['year']!==substr($invoice['date'],0,4)) return null;
    return ['registerNumber'=>$reference['number'],'invoiceNumber'=>$invoice['number'],'invoiceDate'=>$invoice['date'],
        'seller'=>$seller,'buyer'=>$buyer,'sellerInn'=>$sellers['sellers'][0],'totalMinor'=>$total];
}

function diadoc_numbered_workbook_facts(array $book): ?array {
    if (count($book)!==1) return null;
    $rows=array_values($book[0]['rows']);
    $facts=[];
    $patterns=[
        'invoiceDate'=>'~^дата формирования реестра:\h*(\d{2}\.\d{2}\.\d{4})(?:\h*г\.?)?$~iuD',
        'registerNumber'=>'~^реестр\h*№\h*('.DIADOC_TRANSPORT_REGISTER_NUMBER.')$~iuD',
        'invoice'=>'~^к\h+сч[её]т(?:у(?:-фактуре)?|-фактуре)\h*№\h*([\p{L}\d][\p{L}\d./-]{0,79})\h+на\h+сумму:\h*'
            .'([\d\h]+(?:[,.]\d{1,2})?)\h*руб\.?$~iuD',
        'seller'=>'~^исполнитель:\h*(.+)$~iuD',
        'buyer'=>'~^заказчик:\h*(.+)$~iuD',
    ];
    $columns=[];
    foreach ($rows as $offset=>$cells) {
        if (count($facts)===count($patterns)) {
            $columns=diadoc_carrier_workbook_columns(diadoc_carrier_workbook_header($cells),[
                'date'=>['дата и время подачи контейнера'],'container'=>['номер контейнера'],
                'total'=>['итоговая стоимость перевозки, руб.'],'Ставка за рейс'=>['ставка'],
                'Пробег за МКАД'=>['пробег, руб.'],'Простой'=>['простой, сверх нормы, руб'],
                'Перевес'=>['перегруз, руб.'],'Экспедирование'=>['экспедирование, руб.'],
                'Пломба'=>['пломба, руб.'],'Дополнительный адрес'=>['доп. адреса, руб.'],
            ]);
            if (count($columns)===10) break;
        }
        $line=trim(implode(' ',$cells));
        foreach ($patterns as $key=>$pattern) {
            if (preg_match($pattern,$line,$match)!==1) continue;
            if (isset($facts[$key])) return null;
            $facts[$key]=$match;
        }
    }
    if (count($columns)!==10) return null;
    $date=diadoc_transport_numeric_date($facts['invoiceDate'][1]);
    $total=diadoc_invoice_register_minor($facts['invoice'][2]);
    $seller=diadoc_transport_party_name($facts['seller'][1]);
    $buyer=diadoc_transport_party_name($facts['buyer'][1]);
    if ($date===null || $total===null || $total===0 || $seller==='' || $buyer==='') return null;
    $services=diadoc_carrier_workbook_read(array_slice($rows,$offset+1),['columns'=>$columns,'numberedRegister'=>true],$total);
    $pairs=diadoc_invoice_trip_pairs($services);
    $tripTotals=array_column($services,'registerTripTotalMinor');
    if (!$pairs || count($pairs)!==count($tripTotals) || array_sum($tripTotals)!==$total) return null;
    return ['registerNumber'=>diadoc_transport_register_number($facts['registerNumber'][1]),
        'invoiceNumber'=>mb_strtoupper($facts['invoice'][1]),'invoiceDate'=>$date,
        'seller'=>$seller,'buyer'=>$buyer,'totalMinor'=>$total,'rows'=>count($pairs),'pairs'=>$pairs,'services'=>$services];
}

function diadoc_transport_sheet_total(array $rows,int $header,int $numberColumn,int $amountColumn): ?array {
    $sum=0; $count=0; $total=null;
    foreach (array_slice($rows,$header+1) as $cells) {
        $cells=array_filter(array_map('trim',$cells),static fn(string $cell): bool=>$cell!=='');
        if (!$cells) continue;
        $number=$cells[$numberColumn]??'';
        $amount=$cells[$amountColumn]??null;
        if ($total!==null) {
            if ($amount!==null || ctype_digit($number)) return null;
            continue;
        }
        if ($amount===null) return null;
        $minor=diadoc_invoice_register_minor($amount);
        if ($minor===null) return null;
        if (ctype_digit($number) && (int)$number===$count+1) {
            $sum+=$minor;
            $count++;
        } elseif ($count && (count($cells)===1 || (count($cells)===2 && preg_match('/^итого:?$/iu',$number)))) {
            $total=$minor;
        } else return null;
    }
    return $total!==null && $total===$sum ? ['totalMinor'=>$sum,'rows'=>$count] : null;
}

function diadoc_transport_sheet_facts(array $book): ?array {
    if (count($book)!==1) return null;
    $rows=array_values($book[0]['rows']);
    $buyer=''; $heading=null; $header=null;
    foreach ($rows as $offset=>$cells) {
        $text=trim(implode(' ',array_filter($cells,static fn(string $cell): bool=>trim($cell)!=='')));
        if (preg_match('/^заказчик\s*:?\s+(?<buyer>.+)$/iu',$text,$match)) {
            if ($buyer!=='') return null;
            $buyer=diadoc_transport_party_name($match['buyer']);
        }
        if (preg_match('~^реестр\h+перевозок\h*№\h*(?<number>'.DIADOC_TRANSPORT_REGISTER_NUMBER.')\h+(?<seller>.+?)\h+с\h+'
            .'(?<from>\d{1,2}\.\d{1,2}\.\d{4})\h+по\h+(?<to>\d{1,2}\.\d{1,2}\.\d{4})$~iuD',$text,$match)) {
            if ($heading!==null) return null;
            $heading=$match;
        }
        $labels=array_map(static fn(string $cell): string=>mb_strtolower(trim($cell)),$cells);
        $numbers=array_keys($labels,'№',true);
        $amounts=array_keys($labels,'итоговая сумма',true);
        if (count($numbers)===1 && count($amounts)===1) {
            if ($header!==null) return null;
            $header=[$offset,$numbers[0],$amounts[0]];
        }
    }
    if ($buyer==='' || $heading===null || $header===null) return null;
    $seller=diadoc_transport_party_name($heading['seller']);
    $from=diadoc_transport_numeric_date($heading['from']);
    $to=diadoc_transport_numeric_date($heading['to']);
    $amounts=diadoc_transport_sheet_total($rows,...$header);
    if ($seller==='' || $from===null || $to===null || $from>$to || $amounts===null) return null;
    return ['registerNumber'=>diadoc_transport_register_number($heading['number']),'from'=>$from,'to'=>$to,
        'seller'=>$seller,'buyer'=>$buyer]+$amounts;
}
