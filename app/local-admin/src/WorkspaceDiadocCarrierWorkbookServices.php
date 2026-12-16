<?php
declare(strict_types=1);

function diadoc_carrier_workbook_header(array $row): array {
    return array_map(static fn(mixed $value): string=>mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$value)??'')),$row);
}

function diadoc_carrier_workbook_columns(array $headers,array $names): array {
    $result=[];
    foreach ($names as $name=>$aliases) {
        $columns=array_keys(array_intersect($headers,$aliases));
        if (count($columns)>1) return [];
        if ($columns) $result[$name]=$columns[0];
    }
    return $result;
}

function diadoc_carrier_workbook_profile(array $header,array $next): ?array {
    $header=diadoc_carrier_workbook_header($header);
    $next=diadoc_carrier_workbook_header($next);
    $standard=diadoc_carrier_workbook_columns($header,[
        'ordinal'=>['№'],'container'=>['№ контейнера'],'date'=>['дата доставки ктк'],'total'=>['итоговая сумма'],
        'Ставка за рейс'=>['ставка'],'Простой'=>['простой'],'Доставка за МКАД'=>['доставка за мкад'],
        'Сдача КТК за МКАД'=>['сдача ктк за мкад'],'Постановка за МКАД'=>['постановка за мкад'],
        'Экспедирование'=>['экспедирование'],'Дополнительные расходы'=>['доп. расходы'],
    ]);
    if (isset($standard['ordinal'],$standard['container'],$standard['date'],$standard['total'])
        && (isset($standard['Ставка за рейс']) || isset($standard['Простой']))) {
        return ['columns'=>$standard,'start'=>1];
    }

    $itemized=diadoc_carrier_workbook_columns($header,[
        'ordinal'=>['№ п.п.'],'container'=>['контейнер'],'date'=>['дата подачи'],'total'=>['итоговая сумма'],
        'Ставка за рейс'=>['ставка'],'Простой'=>['простой'],'Экспедирование'=>['экспедирование'],
        'Дополнительный адрес'=>['второй адрес'],'Сдача контейнера'=>['расход на сдачу'],'Перевес'=>['перегруз'],
    ]);
    if (isset($itemized['ordinal'],$itemized['container'],$itemized['date'],$itemized['total'],
        $itemized['Ставка за рейс'],$itemized['Простой'],$itemized['Сдача контейнера'],$itemized['Перевес'])) {
        foreach (['Простой'=>'час','Сдача контейнера'=>'км','Перевес'=>'тонн'] as $name=>$unit) {
            $column=$itemized[$name];
            if (($next[$column]??'')!==$unit || !in_array($next[$column+1]??'',['руб','руб.'],true)) return null;
            $itemized[$name]=$column+1;
        }
        return ['columns'=>$itemized,'start'=>2];
    }

    $roadTotal=diadoc_carrier_workbook_columns($header,[
        'container'=>['№ контейнера'],'date'=>['дата погрузки ктк'],'total'=>['итого'],
        'Ставка за рейс'=>['ставка ктк'],'Пробег'=>['стоимость пробега'],'Простой'=>['сумма за простой'],
        'Перевес'=>['перегруз, руб'],'Дополнительный адрес'=>['доп. адрес'],
    ]);
    if (isset($roadTotal['container'],$roadTotal['date'],$roadTotal['total'],$roadTotal['Ставка за рейс'],
        $roadTotal['Пробег'],$roadTotal['Простой'],$roadTotal['Перевес'])) {
        return ['columns'=>$roadTotal,'start'=>1,'totalBeforeHeader'=>true];
    }

    $vat=diadoc_carrier_workbook_columns($header,[
        'ordinal'=>['№ п/п'],'container'=>['контейнер'],'date'=>['дата подачи'],'total'=>['сумма с ндс'],
        'net'=>['сумма'],'tax'=>['ндс 5%'],'Ставка за рейс'=>['согл.став'],
        'Пробег'=>['пробег'],'Простой'=>['простой'],'Перевес'=>['перегруз'],
        'Экспедирование'=>['экспедирование'],'Дополнительные расходы'=>['дополнительные расходы'],
    ]);
    if (isset($vat['ordinal'],$vat['container'],$vat['date'],$vat['total'],$vat['net'],$vat['tax'],$vat['Ставка за рейс'],
        $vat['Пробег'],$vat['Простой'],$vat['Перевес'])) {
        foreach (['Пробег'=>['км'],'Простой'=>['час'],'Перевес'=>['тн']] as $name=>$units) {
            $index=$vat[$name];
            if (!in_array($next[$index]??'',$units,true) || ($next[$index+1]??'')!=='сумма') return null;
            $vat[$name]=$index+1;
        }
        return ['columns'=>$vat,'start'=>2,'vat'=>5];
    }

    $road=diadoc_carrier_workbook_columns($header,[
        'container'=>['№ контейнера'],'Ставка за рейс'=>['ставка на авто'],'vehicle'=>['номер авто'],'route'=>['маршрут'],
        'Пробег за МКАД'=>['км за мкад'],'Перевес'=>['преегруз, т.','перегруз, т.'],'Простой'=>['простой'],
        'Дополнительный адрес'=>['второй адрес'],'Штрафы'=>['штрафы'],'Платная дорога'=>['платная дорога'],
        'Опасный груз'=>['опасник'],'Экспедирование'=>['эксп.'],
    ]);
    if (!isset($road['container'],$road['Ставка за рейс'],$road['vehicle'],$road['route'],$road['Пробег за МКАД'],
        $road['Перевес'],$road['Простой'],$road['Экспедирование']) || $road['vehicle']!==1 || ($header[0]??'')!=='') return null;
    $groups=[];
    foreach (['Пробег за МКАД','Перевес','Простой'] as $name) {
        $quantity=$road[$name];
        if (($header[$quantity+1]??'')!=='цена' || !in_array($header[$quantity+2]??'',['итого','и того'],true)) return null;
        $groups[$name]=[$quantity,$quantity+1];
        $road[$name]=$quantity+2;
    }
    $total=$road['Экспедирование']+1;
    if (($header[$total]??'')!=='итого' || $total<=max($road)) return null;
    $road['total']=$total;
    $road['date']=0;
    return ['columns'=>$road,'start'=>1,'groups'=>$groups];
}

function diadoc_carrier_workbook_quantity_minor(mixed $quantity, int $unitMinor): ?int {
    if ($quantity===null || trim((string)$quantity)==='') return 0;
    if (!preg_match('/^(\d{1,8})(?:[,.](\d{1,3}))?$/D',trim((string)$quantity),$number)) return null;
    $milli=(int)$number[1]*1000+(int)str_pad($number[2]??'',3,'0');
    if ($milli!==0 && $unitMinor>intdiv(PHP_INT_MAX-500,$milli)) return null;
    return intdiv($milli*$unitMinor+500,1000);
}

function diadoc_carrier_workbook_money(mixed $value, bool $idleFormula=false): ?int {
    if ($value===null || trim((string)$value)==='') return 0;
    $minor=diadoc_invoice_register_minor($value);
    if (!$idleFormula || $minor!==null) return $minor;
    if (!preg_match('/^\h*(\d+(?:[,.]\d{1,3})?)\h*ч(?:ас(?:а|ов)?)?\.?\h*[*×xх]\h*'
        .'([\d\h]+(?:[,.]\d{1,2})?)\h*руб\.?\h*\/\h*ч(?:ас)?\.?\h*=\h*([\d\h]+(?:[,.]\d{1,2})?)\h*руб\.?\h*$/iuD',
        (string)$value,$terms)) return null;
    $unit=diadoc_invoice_register_minor($terms[2]);
    $total=diadoc_invoice_register_minor($terms[3]);
    return $unit!==null && $total!==null && diadoc_carrier_workbook_quantity_minor($terms[1],$unit)===$total ? $total : null;
}

function diadoc_numbered_workbook_date(mixed $value): ?string {
    if (is_string($value) && preg_match('/^(\d{2}\.\d{2}\.\d{4})\h+(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',trim($value),$parts)) {
        return diadoc_transport_numeric_date($parts[1]);
    }
    return workspace_carrier_register_date($value);
}

function diadoc_carrier_workbook_read(array $rows,array $profile,?int $expectedTotal): array {
    $columns=$profile['columns'];
    $meta=['ordinal','container','date','total','net','tax','vehicle','route'];
    $charges=array_diff_key($columns,array_flip($meta));
    $services=[];
    $subtotal=0;
    $subtotalNet=0;
    $declared=[];
    $footer=null;
    $headerTotal=$profile['headerTotal']??null;
    $numbered=!empty($profile['numberedRegister']);
    $read=0;
    foreach ($rows as $row) {
        $text=diadoc_carrier_workbook_header($row);
        $container=workspace_carrier_register_container($row[$columns['container']]??'');
        $ordinal=isset($columns['ordinal']) ? ($text[$columns['ordinal']]??'') : '';
        $dateValue=$row[$columns['date']]??null;
        if ($container==='' && !ctype_digit($ordinal)) {
            if ($numbered && $footer!==null && preg_match('/^(?:исполнитель\h*:|заказчик\h*:|генеральный директор\b|должность$|ф\.\s*и\.\s*о\.)/u',$text[0]??'')
                && !array_any($text,static fn(string $cell): bool=>preg_match('/\d/u',$cell)===1)) continue;
            $totalCell=$row[$columns['total']]??null;
            $label=in_array('итого',$text,true) || in_array('итого:',$text,true);
            $onlyTotal=$totalCell!==null && count(array_filter($text,static fn(string $cell): bool=>$cell!==''))===1;
            if ($label || $onlyTotal) {
                if ($read===0 || $footer!==null) return [];
                $footer=diadoc_carrier_workbook_money($totalCell??(isset($columns['net']) ? ($row[$columns['net']]??null) : null));
                if ($footer===null || $footer<=0) return [];
            } elseif (isset($profile['vat'],$columns['Дополнительные расходы']) && in_array(
                $text[$columns['Дополнительные расходы']]??'', ['сумма','ндс 5%'],true)) {
                $kind=$text[$columns['Дополнительные расходы']];
                $amount=diadoc_carrier_workbook_money($row[$columns['net']]??null);
                if ($read===0 || $footer!==null || $amount===null || isset($declared[$kind])) return [];
                $declared[$kind]=$amount;
            } elseif (diadoc_carrier_workbook_money($totalCell)!==0 || ($footer===null && (trim((string)$dateValue)!==''
                || (isset($columns['route']) && ($text[$columns['route']]??'')!=='')))) return [];
            else {
                foreach ($charges as $name=>$column) if (diadoc_carrier_workbook_money($row[$column]??null,$name==='Простой')!==0) return [];
            }
            continue;
        }
        if ($footer!==null || !preg_match('/^[A-Z]{4}\d{7}$/D',$container)
            || (isset($columns['ordinal']) && (!ctype_digit($ordinal) || (int)$ordinal!==$read+1))) return [];
        $date=$numbered ? diadoc_numbered_workbook_date($dateValue) : workspace_carrier_register_date($dateValue);
        if ($date===null && ($numbered || trim((string)$dateValue)!=='')) return [];
        $total=diadoc_carrier_workbook_money($row[$columns['total']]??null);
        if ($total===null || $total<=0) return [];
        $rowSum=0;
        $rowNet=0;
        $offset=count($services);
        foreach ($charges as $name=>$column) {
            $minor=diadoc_carrier_workbook_money($row[$column]??null,$name==='Простой');
            if ($minor===null) return [];
            if (isset($profile['groups'][$name])) {
                [$quantity,$unit]=$profile['groups'][$name];
                $unitMinor=diadoc_carrier_workbook_money($row[$unit]??null);
                if ($unitMinor===null || diadoc_carrier_workbook_quantity_minor($row[$quantity]??null,$unitMinor)!==$minor) return [];
            }
            if ($minor===0) continue;
            $rowNet+=$minor;
            if (isset($profile['vat'])) $minor+=intdiv($minor*$profile['vat']+50,100);
            $rowSum+=$minor;
            $services[]=diadoc_carrier_service_item($name,$minor,$container,$date,'register');
        }
        if ($rowSum===0 && $headerTotal!==null && $date!==null) {
            // This sheet prints a per-container total instead of an itemized rate.
            $services[]=diadoc_carrier_service_item('Итого за рейс по реестру',$total,$container,$date,'register')
                +['registerTripTotalMinor'=>$total,'note'=>'В реестре есть только общая сумма за рейс'];
            $rowSum=$total;
        }
        if ($rowSum!==$total) return [];
        if (($numbered || ($headerTotal!==null && count($services)===$offset+1)) && $services[$offset]['type']==='transport') {
            $services[$offset]['registerTripTotalMinor']=$total;
        }
        if (isset($profile['vat']) && (diadoc_carrier_workbook_money($row[$columns['net']]??null)!==$rowNet
            || diadoc_carrier_workbook_money($row[$columns['tax']]??null)!==$total-$rowNet)) return [];
        $subtotal+=$total;
        $subtotalNet+=$rowNet;
        $read++;
    }
    if ($declared && (($declared['сумма']??null)!==$subtotalNet || ($declared['ндс 5%']??null)!==$subtotal-$subtotalNet)) return [];
    $proved=$footer??$headerTotal;
    return $proved!==null && ($headerTotal===null || $headerTotal===$proved) && $subtotal===$proved
        && ($expectedTotal===null || $expectedTotal===$proved) ? $services : [];
}

function diadoc_carrier_extended_workbook_services(array $book,?int $expectedTotal=null): array {
    $match=null;
    foreach ($book as $sheet) {
        $rows=array_values($sheet['rows']);
        foreach ($rows as $offset=>$header) {
            $profile=diadoc_carrier_workbook_profile($header,$rows[$offset+1]??[]);
            if ($profile===null) continue;
            if ($match!==null) return [];
            $match=[$rows,$offset,$profile];
        }
    }
    if ($match===null) return [];
    [$rows,$offset,$profile]=$match;
    if (!empty($profile['totalBeforeHeader'])) {
        $totals=[];
        foreach (array_slice($rows,0,$offset) as $row) {
            $cells=array_filter(diadoc_carrier_workbook_header($row),static fn(string $cell): bool=>$cell!=='');
            $column=$profile['columns']['total'];
            if (count($cells)===1 && isset($cells[$column])) $totals[]=diadoc_invoice_register_minor($cells[$column]);
        }
        if (count($totals)!==1 || $totals[0]===null || $totals[0]<=0) return [];
        $profile['headerTotal']=$totals[0];
    }
    return diadoc_carrier_workbook_read(array_slice($rows,$offset+$profile['start']),$profile,$expectedTotal);
}

function diadoc_carrier_flat_rate_workbook(array $book,int $expectedTotal): ?array {
    $sheets=array_values(array_filter($book,static fn(array $sheet): bool=>!empty($sheet['rows'])));
    if (count($sheets)!==1 || $expectedTotal<=0) return null;
    $rows=array_values($sheets[0]['rows']);
    $header=null;
    foreach ($rows as $offset=>$cells) {
        $labels=array_filter(diadoc_carrier_workbook_header($cells),static fn(string $label): bool=>$label!=='');
        if (count($labels)!==6) continue;
        $columns=diadoc_carrier_workbook_columns($labels,[
            'date'=>['дата'],'vehicle'=>['а/м'],'route'=>['адрес выгрузки'],
            'container'=>['контейнер'],'containerType'=>['тип ктк'],'Ставка за рейс'=>['ставка, руб'],
        ]);
        if (count($columns)!==6) continue;
        if ($header!==null) return null;
        $header=[$offset,$columns];
    }
    if ($header===null) return null;
    [$offset,$columns]=$header;
    $table=array_slice($rows,$offset+1);
    $declared=array_flip($columns);
    foreach ($table as $row) {
        $extra=array_diff_key(diadoc_carrier_workbook_header($row),$declared);
        if (array_any($extra,static fn(string $value): bool=>$value!=='')) return null;
    }
    $columns['total']=$columns['Ставка за рейс'];
    unset($columns['containerType']);
    $services=diadoc_carrier_workbook_read($table,['columns'=>$columns],$expectedTotal);
    $pairs=diadoc_invoice_trip_pairs($services);
    if (!$pairs || count($pairs)!==count($services)) return null;
    return ['pairs'=>$pairs,'complete'=>true,'missing'=>0,'dateField'=>'дата','undated'=>[],
        'structuredRows'=>true,'services'=>$services];
}
