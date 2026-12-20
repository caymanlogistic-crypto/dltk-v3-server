<?php
declare(strict_types=1);

function diadoc_carrier_service_mapping(string $label): array {
    $name=mb_strtolower(trim($label));
    if ($name==='сверхнормативный простой контейнер'
        || preg_match('/^(?:сверхнормативный\s+)?простой(?:\s+(?:контейнера|автомобиля|транспортного средства|на выгрузке))?$/uD',$name)) {
        return ['type'=>'idle','fields'=>['DL','DM']];
    }
    if (preg_match('/^(?:перевес(?:\s+контейнера)?|простой\s*(?:\+|и)\s*перевес)$/uD',$name)) {
        return ['type'=>'overweight','fields'=>['DL','DM']];
    }
    if ($name==='каждый километр по плановому маршруту') return ['type'=>'transport','fields'=>['Y','CW','CX']];
    if (preg_match('/^(?:автоперевозка|автодоставка|перевозка (?:контейнера|груж[её]ного ктк)|организация перевозки контейнера|доставка в пределах мкад|организация (?:автотранспортных услуг|услуг по перевозке груза по маршруту)|(?:авто)?транспортные услуги|услуги по перевозке|ставка(?:,\s*руб)? за рейс|ставка,\s*руб)\b/u',$name)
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

function diadoc_carrier_rate_proposals(array $reading): array {
    if (($reading['serviceReview']??'')==='revoked' || isset($reading['carrierRates'])) return $reading;
    $rates=[];
    $datedContainers=[];
    $undatedContainers=[];
    $uncertainDates=[];
    foreach ($reading['services']??[] as $index=>$service) {
        $extra=diadoc_carrier_mkad_service($service['label']??'');
        if ($extra) {
            $reading['services'][$index]['fields']=[];
            $reading['services'][$index]['type']='review';
            $reading['services'][$index]['note']=$service['note']??'Не удалось однозначно включить выезд за МКАД в ставку перевозки';
            unset($reading['services'][$index]['fieldLabel']);
        } elseif (($service['fields']??[])!==['Y','CW','CX']) {
            continue;
        }
        $container=$service['container']??'';
        $date=$service['date']??null;
        $dateTo=$service['dateTo']??$date;
        $amount=$service['amountMinor']??null;
        if (!preg_match('/^[A-Z]{4}[0-9]{7}$/D',$container)) continue;
        $ambiguous=false;
        $labelDate=diadoc_carrier_invoice_position_date($service['label']??'',$ambiguous);
        if ($ambiguous || ($labelDate!==null && $labelDate!==$date)) {
            $uncertainDates[$container][]=[null,null];
            continue;
        }
        if ($dateTo!==$date) {
            $uncertainDates[$container][]=$dateTo<$date ? [null,null] : [$date,$dateTo];
            continue;
        }
        if ($date===null) $undatedContainers[$container]=true;
        else $datedContainers[$container]=true;
        $key=$container.':'.$date;
        $rates[$key]['container']=$container;
        $rates[$key]['date']=$date;
        $rates[$key][$extra?'extra':'base'][$index]=$amount;
    }

    foreach ($rates as $rate) {
        $base=$rate['base']??[];
        $extra=$rate['extra']??[];
        if (count($base)!==1 || !$extra) continue;
        $container=$rate['container'];
        $date=$rate['date'];
        if ($date===null ? isset($datedContainers[$container]) : isset($undatedContainers[$container])) continue;
        foreach ($uncertainDates[$container]??[] as [$from,$to]) {
            if ($date===null || $from===null || ($from<=$date && $date<=$to)) continue 2;
        }
        $amounts=$base+$extra;
        if (array_filter($amounts,static fn ($amount) => !is_int($amount) || $amount<=0)) continue;
        diadoc_carrier_store_combined_rate($reading,[
            'container'=>$rate['container'],'date'=>$rate['date'],
            'baseMinor'=>reset($base),'extraMinor'=>array_sum($extra),'amountMinor'=>array_sum($amounts),
            'fields'=>['Y','CW','CX'],'sourceRows'=>array_keys($amounts),
        ]);
    }
    return $reading;
}

function diadoc_carrier_store_combined_rate(array &$reading,array $rate,?int $existing=null): void {
    if ($existing===null) $reading['carrierRates'][]=$rate;
    else $reading['carrierRates'][$existing]=$rate;
    foreach ($rate['sourceRows'] as $index) {
        $reading['services'][$index]['fields']=[];
        $reading['services'][$index]['type']='part_of_carrier_rate';
        $reading['services'][$index]['note']='Учтено в общей ставке перевозки';
        unset($reading['services'][$index]['fieldLabel']);
    }
}

function diadoc_carrier_empty_return_rates(array $reading): array {
    if (($reading['source']??null)!=='invoice' || !empty($reading['missing'])) return $reading;
    $services=$reading['services']??[];
    $total=$reading['serviceInvoiceTotal']??null;
    if (!is_int($total) || $total<=0 || array_sum(array_column($services,'amountMinor'))!==$total) return $reading;
    $byContainer=$tripContainers=[];
    foreach ($services as $index=>$line) {
        if (($line['amountMinor']??null)===0) continue;
        $container=$line['container']??null;
        if ($container===null) return $reading;
        $byContainer[$container][$index]=$line;
        if (($line['tripResult']['state']??null)==='found' && !empty($line['tripResult']['row'])) {
            $tripContainers[$line['tripResult']['row']][$container]=true;
        }
    }
    foreach ($byContainer as $container=>$lines) {
        $returns=array_filter($lines,static fn(array $line): bool=>($line['fields']??null)===[]
            && ($line['type']??null)==='review'
            && preg_match('/^сдача\h+порожнего(?:\h+контейнера)?\h+([A-Z]{4}\d{7})$/iuD',trim($line['label']??''),$matches)
            && strtoupper($matches[1])===$container);
        if (count($returns)!==1 || count($lines)<2) continue;
        $index=array_key_first($returns);
        $return=$returns[$index];
        $trip=$return['tripResult']??[];
        $date=$return['date']??null;
        if (($trip['state']??null)!=='found' || empty($trip['row']) || count($tripContainers[$trip['row']])!==1
            || ($date===null && empty($reading['invoiceDateHint']))) continue;
        foreach ($lines as $line) {
            if (($line['source']??null)!=='invoice' || ($line['tripResult']['state']??null)!=='found'
                || ($line['tripResult']['row']??null)!==$trip['row'] || ($line['date']??null)!==$date
                || ($line['dateTo']??$date)!==$date || !empty($line['dateConflict'])
                || !is_int($line['amountMinor']??null) || $line['amountMinor']<=0) continue 2;
        }
        $other=array_diff_key($lines,$returns);
        $otherKeys=array_keys($other);
        $base=reset($other);
        $existing=null;
        if (count($other)===1 && ($base['fields']??null)===['Y','CW','CX']) {
            $rate=['container'=>$container,'date'=>$date,'baseMinor'=>$base['amountMinor'],'extraMinor'=>0,
                'amountMinor'=>$base['amountMinor'],'fields'=>['Y','CW','CX'],'tripResult'=>$trip,
                'label'=>'Ставка с учётом сдачи порожнего','sourceRows'=>$otherKeys];
        } else {
            $matches=array_filter($reading['carrierRates']??[],static fn(array $rate): bool=>
                $rate['container']===$container && $rate['date']===$date && ($rate['tripResult']??[])===$trip
                && count($rate['sourceRows'])===count($otherKeys) && !array_diff($otherKeys,$rate['sourceRows']));
            if (count($matches)!==1) continue;
            $existing=array_key_first($matches);
            $rate=$matches[$existing];
            $rate['label']='Общая ставка перевозки';
        }
        $rate['extraMinor']+=$return['amountMinor'];
        $rate['amountMinor']+=$return['amountMinor'];
        $rate['sourceRows'][]=$index;
        diadoc_carrier_store_combined_rate($reading,$rate,$existing);
    }
    return $reading;
}

function diadoc_carrier_mkad_service(string $label): bool {
    return preg_match('/^(?:пробег|перепробег|выезд|доставка(?:\h+контейнера)?)\h+за\h+мкад(?:\h*,?\h*руб\.?)?'
        .'(?:[\h,;]+дата\h+(?:рейса|перевозки|загрузки|погрузки|вывоза)\h*[:№]?\h*\d{2}\.\d{2}\.\d{4})*$/iuD',
        trim($label))===1;
}

function diadoc_carrier_invoice_services(string $text,bool $verifiedCarrierLayout=false): array {
    $text=preg_replace('/\R/u',"\n",$text)??$text;
    $headerPattern='/^\h*№(?:\h*1)?\s+(?:артикул\s+)?(?:товары\h*\(работы,\h*услуги\)|наименование(?:\h+услуги)?|(?<code>товар\h*\(услуга\)\s+код))\s+'
        .'(?:кол[-‐‑–]во|количество)\s+(?:ед\.?(?:\h+изм\.?)?\s+)?цена\s+(?:(?<vat>ставка\s+ндс\s+сумма\s+ндс)\s+)?сумма\h*$/imu';
    if (preg_match_all($headerPattern,$text,$headers,PREG_OFFSET_CAPTURE)!==1) {
        return diadoc_carrier_single_transport_vat_service($text) ?: diadoc_carrier_raw_vat_services($text);
    }
    [$header,$offset]=$headers[0][0];
    $tail=substr($text,$offset+strlen($header));
    $money='(?:\d{1,9}|\d{1,3}(?:\h\d{3}){1,2})[,.]\d{2}';
    $totalPattern='/^\h*(?<kind>итого(?:\h+к\h+оплате)?|всего(?:\h+к\h+оплате)?)\h*:?'
        .'\h*(?:\n\h*)?(?<amount>'.$money.')\h*(?:руб\.?|р\.?|RUB|₽)?\h*$/imu';
    if (!preg_match_all($totalPattern,$tail,$totals,PREG_SET_ORDER|PREG_OFFSET_CAPTURE)) return [];
    $total=null;
    $kinds=[];
    foreach ($totals as $footer) {
        $kind=preg_replace('/\h+/u',' ',mb_strtolower($footer['kind'][0]));
        $amount=diadoc_invoice_register_minor($footer['amount'][0]);
        if ($amount===null || $amount===0 || isset($kinds[$kind]) || ($total!==null && $total!==$amount)) {
            return diadoc_carrier_single_transport_vat_service($text);
        }
        $kinds[$kind]=true;
        $total=$amount;
    }
    $body=substr($tail,0,$totals[0][0][1]);
    $hasCode=($headers['code'][0][0]??'')!=='';
    if ($hasCode) {
        $body=preg_replace('/^\h*1\h+2\h+3\h+4\h+5\h+6\h+7\h*\n/mu','',$body)??$body;
    }
    // In a raw PDF the position number may occupy its own line. A quantity or unit never starts a position.
    $unit='(?:шт\.?|шту(?:ка|ки|к)|рейс(?:а|ов)?|усл\.?|услуг(?:а|и)?|час(?:а|ов)?|ч\.?|км)';
    $positionStart='(?=\h*\d{1,3}(?:\h+|\h*\n\h*)(?!'.$unit.'\h*(?:\d|\n|$))\p{L})';
    $positions=preg_split('/\n'.$positionStart.'/iu',$body)?:[];
    if (trim(array_shift($positions)??'')!=='' || !$positions || count($positions)>500) return [];
    if ($verifiedCarrierLayout && preg_match_all('/^\h*всего\h+наименований\b/imu',$tail)>1) return [];
    $countMismatch=preg_match('/^\h*всего\h+наименований\h+(\d+)\b/imu',$tail,$count) && (int)$count[1]!==count($positions);
    if ($countMismatch && (!$verifiedCarrierLayout || (int)$count[1]!==1 || count($positions)<2 || $hasCode
        || !isset($kinds['итого'],$kinds['всего к оплате'])
        || preg_match_all('/^\h*всего\h+наименований\h+1,\h+на\h+сумму\h+('.$money.')\h+рублей\h*$/imu',$tail,$declared)!==1
        || diadoc_invoice_register_minor($declared[1][0])!==$total)) return [];
    $hasVat=($headers['vat'][0][0]??'')!=='';
    $services=[];
    $sum=0;
    foreach ($positions as $index=>$position) {
        if (!preg_match('/^\h*(\d{1,3})\s+/u',$position,$ordinal) || (int)$ordinal[1]!==$index+1) return [];
        $content=substr($position,strlen($ordinal[0]));
        if ($hasCode) {
            $content=preg_replace('/\h+\d{8,14}(?=\h+\d+\h+'.$unit.'\h+'.$money.')/iu','',$content)??$content;
            // Some forms print the quantity and the integer grand total again in the table footer.
            if (count($positions)===1 && preg_match('/\n\h*(\d{1,6})\h+(\d[\d\h]*)\h*\n?\h*$/uD',$content,$repeat,PREG_OFFSET_CAPTURE)
                && diadoc_invoice_register_minor($repeat[2][0])===$total) {
                $detail=substr($content,0,$repeat[0][1]);
                if (preg_match('/\h+'.preg_quote($repeat[1][0],'/').'\h+'.$unit.'\h+'.$money.'\h+'.$money.'\h*$/iuD',$detail)) {
                    $content=$detail;
                }
            }
        }
        $row=diadoc_carrier_invoice_position($content,$unit,$money,$hasVat);
        if ($row===null && !$hasVat && $index===0 && count($positions)===1
            && preg_match('/^(?<label>.+?)\s+(?<price>'.$money.')\h+(?<amount>'.$money.')\h*$/suD',rtrim($content),$aggregate)
            && (diadoc_invoice_mentions_register($aggregate['label'])
                || preg_match('/\bпо\s+реестру\s+соверш[её]нных\s+перевозок\b/iu',$aggregate['label']))
            && diadoc_invoice_register_minor($aggregate['price'])===$total
            && diadoc_invoice_register_minor($aggregate['amount'])===$total) {
            $row=diadoc_carrier_invoice_described_service($aggregate['label'],$total);
        }
        if ($row===null) return [];
        $services[]=$row;
        $sum+=$row['amountMinor'];
    }
    if ($sum!==$total) return [];
    if ($verifiedCarrierLayout && !$hasVat) {
        $typed=diadoc_carrier_verified_invoice_positions($services);
        if ($typed) return $typed;
    }
    return $countMismatch ? [] : $services;
}

function diadoc_carrier_verified_invoice_positions(array $services): array {
    // The form prints one common count for the service even when it lists separate container charges.
    $container='[A-ZА-Я]{4}[\h-]*\d{7}';
    $route='~^услуга\h+автопере?возки\h+контейнера\h+'.$container
        .'\h+\((?:20|40|45)\)\h+(?<date>\d{2}\.\d{2}\.\d{4})\h+(?<route>.+)$~iuD';
    $idle='~^'.$container.'\h+простой\h+(?:[1-9]\d{0,3}\h*ч(?:\h+[1-5]?\d\h*мин)?|(?:[1-9]|[1-5]\d)\h*мин)$~iuD';
    foreach ($services as &$line) {
        if ($line['container']===null || $line['amountMinor']<=0) return [];
        if (preg_match($route,$line['label'],$match)) {
            $date=workspace_carrier_register_date($match['date']);
            $mapping=diadoc_carrier_service_mapping('Перевозка контейнера '.$match['route']);
            if ($date===null || $mapping['type']!=='transport'
                || preg_match('/\b(?:\d{1,2}\.\d{1,2}\.\d{2,4}|\d{4}-\d{2}-\d{2})\b/u',$match['route'])) return [];
            $line['date']=$date;
        } elseif (preg_match($idle,$line['label'])) {
            $mapping=diadoc_carrier_service_mapping('Простой');
        } else {
            return [];
        }
        $line=array_replace($line,$mapping);
    }
    unset($line);
    return $services;
}

function diadoc_carrier_single_transport_vat_service(string $text): array {
    $header='/^\h*№\h+Товары\h*\(работы,\h*услуги\)\h+Кол[-‐‑–]во\h+Ед\.\h*(?:изм\.)?\h+Цена\h+Сумма\h*\n'
        .'(?:\h*изм\.\h*\n)?/imu';
    $money='(?:\d{1,9}|\d{1,3}(?:\h\d{3}){1,2})[,.]\d{2}';
    $footer='/^\h*Итого\h*:\h*(?<net>'.$money.')\h*\n\h*Сумма\h+НДС\h*:\h*(?<tax>'.$money.')'
        .'\h*\n\h*Всего\h+к\h+оплате\h*:\h*(?<gross>'.$money.')'
        .'\h*\n\h*Всего\h+наименований\h+1\h*,?\h+на\h+сумму\h+(?<declared>'.$money.')\h+руб\.?\h*$/imu';
    if (preg_match_all($header,$text,$headers,PREG_OFFSET_CAPTURE)!==1
        || preg_match_all($footer,$text,$footers,PREG_SET_ORDER|PREG_OFFSET_CAPTURE)!==1) return [];
    [$heading,$start]=$headers[0][0];
    $start+=strlen($heading);
    if (preg_match_all('/^\h*(?:Итого(?:\h+к\h+оплате)?|Сумма\h+НДС|Всего\h+к\h+оплате)\h*:/imu',
        substr($text,$start))!==3) return [];
    $footer=$footers[0];
    if ($footer[0][1]<=$start) return [];
    $body=substr($text,$start,$footer[0][1]-$start);
    $row='/^\h*1\h+(?<label>Организация\h+услуг\h+по\h+перевозке\h+груза\h+по\h+маршруту\h+\S[^\n]*?)'
        .'\h{2,}1(?:[.,]0{1,3})?\h{2,}(?<price>'.$money.')\h{2,}(?<amount>'.$money.')\h*\n'
        .'(?<route>(?:\h{2,}[^\d\s][^\n]*\n){0,4}?)\h*(?<container>[A-Z]{4}\d{7})\s*$/iuD';
    if (preg_match($row,$body,$line)!==1) return [];
    $net=diadoc_invoice_register_minor($footer['net'][0]);
    $tax=diadoc_invoice_register_minor($footer['tax'][0]);
    $gross=diadoc_invoice_register_minor($footer['gross'][0]);
    if ($net===null || $tax===null || $tax<=0 || $tax>$net || $gross!==$net+$tax
        || diadoc_invoice_register_minor($line['price'])!==$net || diadoc_invoice_register_minor($line['amount'])!==$net
        || diadoc_invoice_register_minor($footer['declared'][0])!==$gross) return [];
    $label=trim(preg_replace('/\s+/u',' ',$line['label'].' '.$line['route'])??'');
    if (preg_match('/(?<!\p{L})'.$money.'(?!\d)/u',$label)) return [];
    $service=diadoc_carrier_invoice_described_service($label.' '.strtoupper($line['container']),$gross);
    return ($service['type']??null)==='transport' && $service['container']===strtoupper($line['container']) ? [$service] : [];
}

function diadoc_carrier_raw_vat_services(string $text): array {
    $header='/^\h*№\s+Наименование\s+товара\s+Единица\s+изме-\s+рения\s+Коли-\s+чество\s+Цена\s+Налоговая\s+ставка\s+Сумма\s+НДС\s+Сумма\h*$/miu';
    $money='(?:\d{1,9}|\d{1,3}(?:\h\d{3}){1,2})[,.]\d{2}';
    $footer='/^\h*Итого:\s+(?<net>'.$money.')\s+Сумма\h+НДС:\s+(?<tax>'.$money.')'
        .'\s+Всего\h+к\h+оплате:\s+(?<gross>'.$money.')\s+Всего\h+наименований\h+(?<count>\d{1,3})\b/miu';
    if (preg_match_all($header,$text,$headers,PREG_OFFSET_CAPTURE)!==1
        || preg_match_all($footer,$text,$footers,PREG_SET_ORDER|PREG_OFFSET_CAPTURE)!==1) return [];
    [$heading,$start]=$headers[0][0];
    $start+=strlen($heading);
    $end=$footers[0][0][1];
    if ($end<=$start) return [];
    $row='/\G\s*(?<number>\d{1,3})\s+(?<label>[^\r\n]+)\n\h*(?<container>[A-Z]{4}\d{7})\h*\n'
        .'\h*(?:усл\.?|км|шт\.?)\s+(?<qty>\d{1,4})\s+(?<price>'.$money.')\s+'
        .'(?<vat>\d{1,2})%\s+(?<tax>'.$money.')\s+(?<gross>'.$money.')\h*(?:\n|$)/u';
    $body=substr($text,$start,$end-$start);
    $offset=$netTotal=$taxTotal=0;
    $services=[];
    while (preg_match($row,$body,$match,0,$offset)) {
        $quantity=(int)$match['qty'];
        $price=diadoc_invoice_register_minor($match['price']);
        $gross=diadoc_invoice_register_minor($match['gross']);
        $tax=diadoc_invoice_register_minor($match['tax']);
        if ($quantity===0 || $price===null || $gross===null || $tax===null || $gross<=$tax
            || (int)$match['number']!==count($services)+1) return [];
        $net=$gross-$tax;
        // The printed unit price can be rounded to cents before multiplication.
        if (abs($quantity*$price-$net)>intdiv($quantity,2)
            || $tax!==intdiv($net*(int)$match['vat']+50,100)) return [];
        $label=trim($match['label']);
        $services[]=diadoc_carrier_service_item($label,$gross,$match['container'],diadoc_carrier_invoice_position_date($label),'invoice');
        $netTotal+=$net;
        $taxTotal+=$tax;
        $offset+=strlen($match[0]);
    }
    $total=$footers[0];
    return trim(substr($body,$offset))==='' && count($services)===(int)$total['count'][0]
        && $netTotal===diadoc_invoice_register_minor($total['net'][0]) && $taxTotal===diadoc_invoice_register_minor($total['tax'][0])
        && $netTotal+$taxTotal===diadoc_invoice_register_minor($total['gross'][0]) ? $services : [];
}

function diadoc_carrier_invoice_position(string $position,string $unit,string $money,bool $hasVat): ?array {
    $qty='(?:\d{1,6}|\d{1,3}\h\d{3})(?:[,.]\d{1,3})?';
    $vat=$hasVat ? '\h+(?:\d{1,2}(?:[,.]\d{1,2})?\h*%|без\h+ндс)\h+(?<vat>'.$money.')' : '';
    // A unit without a quantity is possible when text extraction misses the single-unit cell.
    $columns='/(?<!\S)(?:(?<qty>'.$qty.')(?:\h+'.$unit.')?|'.$unit.')\h+(?<price>'.$money.')'.$vat
        .'\h+(?<amount>'.$money.')\h*$/iuD';
    $parts=explode("\n",$position);
    $matches=[];
    foreach ($parts as $index=>$part) {
        if (preg_match($columns,$part,$match,PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL)) $matches[$index]=$match;
    }
    if (count($matches)>1) return null;
    if ($matches) {
        $index=array_key_first($matches);
        $match=$matches[$index];
        $parts[$index]=substr($parts[$index],0,$match[0][1]);
        $label=implode(' ',$parts);
    } else {
        $parts=array_values(array_filter(array_map('trim',$parts),static fn(string $part): bool=>$part!==''));
        $tails=[];
        // Join only whole cells at the end of a raw position. A trailer or a street number cannot be part of an amount.
        for ($count=2; $count<=min(6,count($parts)-1); $count++) {
            $tail=implode(' ',array_slice($parts,-$count));
            if (preg_match($columns,$tail,$candidate,PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL) && $candidate[0][1]===0
                && diadoc_carrier_invoice_position_amount($candidate)!==null) $tails[$count]=$candidate;
        }
        if (count($tails)!==1) return null;
        $count=array_key_first($tails);
        $match=$tails[$count];
        $label=implode(' ',array_slice($parts,0,-$count));
    }
    $amount=diadoc_carrier_invoice_position_amount($match);
    if ($amount===null) return null;
    return diadoc_carrier_invoice_described_service($label,$amount);
}

function diadoc_carrier_invoice_described_service(string $label,int $amount): ?array {
    $label=trim(preg_replace('/\s+/u',' ',$label)??$label);
    if (!preg_match('/\p{L}/u',$label)) return null;
    $containers=diadoc_carrier_invoice_position_containers($label);
    if (count($containers)>1) {
        return ['label'=>$label,'amountMinor'=>$amount,'container'=>null,'date'=>null,'source'=>'invoice','type'=>'review','fields'=>[],
            'note'=>'Одна общая сумма за несколько контейнеров; в счёте нет сумм по каждому контейнеру.'];
    }
    $date=diadoc_carrier_invoice_position_date($label);
    if ($date!==null && count($containers)===1 &&
        preg_match('~^оказание\h+транспортных\h+услуг\h+на\h+основании\h+реестра\h+№\h*[\p{L}\d./-]+\h+от\h+\d~iu',$label)
        && preg_match('/\bТРН\h*№\h*([A-ZА-Я]{4}[\h-]*\d{7})$/iuD',$label,$reference)
        && workspace_carrier_register_container($reference[1])===$containers[0]) {
        return diadoc_carrier_service_item('Транспортные услуги',$amount,null,$date,'invoice')+['transportReference'=>$containers[0]];
    }
    $clean=$containers ? trim(preg_replace('/(?<![\p{L}\d])[A-ZА-Я]{4}[\h-]*\d{7}(?![\p{L}\d])/iu','',$label)??$label," ;,.") : $label;
    $item=diadoc_carrier_service_item($clean==='' ? $label : $clean,$amount,$containers[0]??null,$date,'invoice');
    if (!in_array($item['type'],['idle','overweight'],true) && !diadoc_carrier_mkad_service($clean)) $item['label']=$label;
    return $item;
}

function diadoc_carrier_invoice_position_containers(string $label): array {
    preg_match_all('/(?<![\p{L}\d])[A-ZА-Я]{4}[\h-]*\d{7}(?![\p{L}\d])/iu',$label,$codes);
    return array_values(array_unique(array_filter(array_map('workspace_carrier_register_container',$codes[0]),
        static fn(string $code): bool=>preg_match('/^[A-Z]{4}\d{7}$/D',$code)===1)));
}

function diadoc_carrier_invoice_position_amount(array $match): ?int {
    $amount=diadoc_invoice_register_minor($match['amount'][0]);
    $price=diadoc_invoice_register_minor($match['price'][0]);
    $tax=isset($match['vat'][0]) ? diadoc_invoice_register_minor($match['vat'][0]) : 0;
    return $amount!==null && $price!==null && $tax!==null
        && diadoc_carrier_invoice_position_amount_matches($match['qty'][0],$price,$amount,$tax) ? $amount : null;
}

function diadoc_carrier_invoice_position_amount_matches(?string $quantity,int $price,int $amount,int $tax): bool {
    $quantity=preg_replace('/\h+/u','',$quantity??'1');
    if (!preg_match('/^(\d{1,6})(?:[,.](\d{1,3}))?$/D',$quantity??'',$decimal)) return false;
    $fraction=$decimal[2]??'';
    $scale=10**strlen($fraction);
    $units=(int)$decimal[1]*$scale+(int)$fraction;
    $round=intdiv($scale,2);
    if ($units===0 || ($price>0 && $units>intdiv(PHP_INT_MAX-$round,$price))) return false;
    $value=intdiv($units*$price+$round,$scale);
    return $value===$amount || ($tax<=$amount && $value===$amount-$tax);
}

function diadoc_carrier_invoice_position_date(string $label,?bool &$ambiguous=null): ?string {
    $ambiguous=false;
    $date='\d{2}\.\d{2}\.\d{4}';
    $dropoff=diadoc_carrier_invoice_dropoff_date($label,$ambiguous);
    if ($dropoff!==null || $ambiguous) return $dropoff;
    $explicit='/\b(?:дата\h+(?:рейса|перевозки|загрузки|погрузки|вывоза)|(?:за|по)?грузка)'
        .'\h*[:№]?\h*(?<date>\d{2}\.\d{2}\.(?:\d{4}|\d{2}))(?!\d)/iu';
    $count=preg_match_all($explicit,$label,$matches);
    if ($count>0) {
        $dates=array_unique(array_map('workspace_carrier_register_date',$matches['date']));
        $explicitDate=count($dates)===1 ? reset($dates) : null;
        $ambiguous=$explicitDate===null;
        return $explicitDate;
    }
    if (preg_match('/^транспортные\h+услуги\h+от\h+('.$date.')\h+по\h+маршруту\b/iu',$label,$m)) {
        $explicitDate=workspace_carrier_register_date($m[1]);
        $ambiguous=$explicitDate===null;
        return $explicitDate;
    }
    if (preg_match('/\bпо\h+маршруту\h*:\h*[^();]{1,200}\(('.$date.')\)\h*[-–—]\h*[^();]{1,200}\(('.$date.')\)\h*;/iu',$label,$m)) {
        $from=workspace_carrier_register_date($m[1]);
        $to=workspace_carrier_register_date($m[2]);
        $ambiguous=$from===null || $to===null || $from>$to;
        return $ambiguous ? null : $from;
    }
    if (preg_match('/^перевозка\h+контейнера\h*:\h*.+?\bпо\h+маршруту\h*:\h*[^;]+,\h*('.$date.')$/iuD',$label,$m)
        && preg_match_all('/(?<!\d)'.$date.'(?!\d)/u',$label)===1) return workspace_carrier_register_date($m[1]);
    return diadoc_carrier_invoice_dated_route_date($label,$ambiguous);
}

function diadoc_carrier_invoice_dropoff_date(string $label,?bool &$ambiguous=null,?bool &$expeditionRate=null): ?string {
    $ambiguous=false;
    $expeditionRate=false;
    $date='\d{2}\.\d{2}\.\d{4}';
    $container='\bконт(?:ейнер(?:а)?)?\.?\h*[:№]?\h*(?:(?:20|40|45)\h*)?(?:\([^()]{1,30}\)\h*)?'
        .'[A-ZА-Я]{4}[\h-]*\d{7}(?![\p{L}\d])';
    if (preg_match('/^транспортные\h+услуги\h+по\h+маршруту\h*:/iu',$label)
        && ($markers=preg_match_all('/\bдата\h+(?:выгрузки|разгрузки)\b/iu',$label))>0) {
        $stated=$markers===1 && preg_match('/'.$container.'/iu',$label)
            && preg_match('/\bдата\h+(?:выгрузки|разгрузки)\h*[:№]?\h*('.$date.')(?!\d)/iu',$label,$match)
            && !diadoc_carrier_invoice_route_additional_date(str_replace($match[0],'',$label))
            ? workspace_carrier_register_date($match[1]) : null;
        $ambiguous=$stated===null;
        return $stated;
    }
    if (!preg_match('/^транспортно[-‐‑–]экспедиционные\h+услуги\b.*\(погрузка\b/iu',$label)) return null;
    $ambiguous=true;
    $route='/\(погрузка\h+[^();]+?,\h*(?<pickup>'.$date.')\h+[-–—]\h+разгрузка\h+(?<stops>[^()]+)\)/iu';
    if (!preg_match('/'.$container.'/iu',$label) || preg_match_all($route,$label,$matches,PREG_SET_ORDER)!==1
        || diadoc_carrier_invoice_route_additional_date(str_replace($matches[0][0],'',$label))) {
        return null;
    }
    $route=$matches[0];
    $pickup=workspace_carrier_register_date($route['pickup']);
    $dates=[];
    foreach (explode(';',$route['stops']) as $stop) {
        if (!preg_match('/^\h*\p{L}[^();]+?,\h*('.$date.')\h*$/uD',$stop,$match)) return null;
        $dates[]=workspace_carrier_register_date($match[1]);
    }
    if (preg_match_all('/(?<!\d)'.$date.'(?!\d)/u',$label)!==count($dates)+1
        || count(array_unique($dates,SORT_REGULAR))!==1 || $pickup===null || $dates[0]===null || $dates[0]<$pickup) return null;
    $ambiguous=false;
    $afterRoute=substr($label,strpos($label,$route[0])+strlen($route[0]));
    $expeditionRate=preg_match('/^[\h.,;]*'.$container.'[\h.,;]*$/iuD',$afterRoute)===1;
    return $dates[0];
}

function diadoc_carrier_invoice_dated_route_date(string $label,?bool &$ambiguous=null): ?string {
    $ambiguous=false;
    $position='/^автоперевозка\h+контейнера\h+[A-Z]{4}\d{7}\h+(\d{2}\.\d{2}\.\d{4})\h*г\.(?=\h|$)/iu';
    if (!preg_match($position,$label,$match)) return null;
    $route=substr($label,strlen($match[0]));
    if (diadoc_carrier_invoice_route_additional_date($route)) {
        $ambiguous=true;
        return null;
    }
    $documentReference='/\b(?:э?трн|упд|сч[её]т\p{L}*|накладн\p{L}*|договор\p{L}*|реестр\p{L}*|заявк\p{L}*|акт[ауе]?)\b/iu';
    if (!preg_match('/^\h+\p{L}[\p{L}\d.()\h]{0,80}\h+[-–—]\h+\p{L}/u',$route)
        || preg_match($documentReference,$label) || count(carrier_inbox_text_trip_lines($label,true))!==1) return null;
    $explicitDate=workspace_carrier_register_date($match[1]);
    $ambiguous=$explicitDate===null;
    return $explicitDate;
}

function diadoc_carrier_invoice_route_additional_date(string $route): bool {
    $numericDate='/(?<!\d)(?:\d{1,2}[.\/-]\d{1,2}[.\/-](?:\d{4}|\d{2})|\d{4}-\d{2}-\d{2})(?!\d)/u';
    $labelledShortDate='/\b(?:дата\h+\p{L}+|подача|выгрузка|разгрузка|погрузка|вывоз)\h*[:№]?\h*\d{1,2}-\d{1,2}(?![\d-])/iu';
    if (preg_match($numericDate,$route) || preg_match($labelledShortDate,$route)
        || preg_match('/^\h*(?:(?:с|по|до)\h+|[-–—]\h*)\d/iu',$route)) return true;
    $writtenDate='/(?<![\p{L}\d])(?<day>\d{1,2})\h+(?<written_month>[а-яё]+)\b(?:\h+(?<year>\d{4})(?!\d))?/iu';
    $streetName='/\b(?:улиц[аеуы]|ул|проспект[аеу]?|пр-т|переул(?:ок|ка|ке|ку)|пер|проезд[аеу]?)\.?\h*(?:имени\h+)?$/iu';
    preg_match_all($writtenDate,$route,$dates,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
    foreach ($dates as $candidate) {
        $prefix=substr($route,0,$candidate[0][1]);
        if (preg_match($streetName,$prefix)) continue;
        // A leap year only verifies that the day and month exist. No year is inferred for the invoice.
        $calendarDate=['day'=>$candidate['day'][0],'written_month'=>$candidate['written_month'][0],
            'numeric_month'=>'','year'=>$candidate['year'][0]??'2000'];
        if (diadoc_invoice_reference_date($calendarDate)!==null) return true;
    }
    $partialDate='/(?<![\p{L}\d.\/])(?<day>\d{1,2})[.\/](?<month>\d{1,2})(?![\d\/]|\.\d)(?=г\.|[^\p{L}]|$)'
        .'(?!\h*(?:₽|руб\b|рублей\b|р\.|RUB\b))/iu';
    $addressOrPrice='/\b(?:д(?:ом)?|стр(?:оение)?|корп(?:ус)?|кв|цена|сумма|ставка)\.?\h*[:№]?\h*$/iu';
    preg_match_all($partialDate,$route,$dates,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
    foreach ($dates as $candidate) {
        $prefix=substr($route,0,$candidate[0][1]);
        if (checkdate((int)$candidate['month'][0],(int)$candidate['day'][0],2000) && !preg_match($addressOrPrice,$prefix)) return true;
    }
    return false;
}

function diadoc_carrier_invoice_dated_route_reading(array $reading): array {
    if (($reading['amountSource']??null)==='xml' || !empty($reading['missing']) || count($reading['services']??[])!==1) return $reading;
    $service=$reading['services'][0]??[];
    $total=$reading['serviceInvoiceTotal']??null;
    $container=$service['container']??null;
    if ($container===null || !empty($service['dateTo'])) return $reading;
    $label=$service['label']??'';
    $date=diadoc_carrier_invoice_dropoff_date($label,$ambiguous,$expeditionRate);
    $tripRate=false;
    if ($expeditionRate && !preg_match('/\b(?:дополнительно|погрузочно[-‐‑–]разгрузоч\p{L}*)\b/iu',$label)) {
        $transportLabel=preg_replace('/^транспортно[-‐‑–]экспедиционные\h+услуги\b/iu','Транспортные услуги',$label);
        $tripRate=diadoc_carrier_service_mapping(
            preg_replace('/(\()погрузка\h+|([-–—]\h+)разгрузка\h+/iu','$1$2',$transportLabel))['type']==='transport';
    }
    if ($date===null && !$ambiguous) {
        $date=diadoc_carrier_invoice_dated_route_date($label,$ambiguous);
    }
    if ($ambiguous && diadoc_carrier_invoice_position_date($label)===null) {
        $reading['pairs']=array_values(array_filter($reading['pairs']??[],static fn(array $pair): bool=>$pair['container']!==$container));
        $reading['undated']=array_values(array_diff($reading['undated']??[],[$container]));
        $reading['state']='partial';
        return $reading;
    }
    if ($date===null || (!$tripRate && ($service['type']??null)!=='transport') || ($service['date']??$date)!==$date
        || !is_int($total) || $total<=0 || $total!==($service['amountMinor']??null)) return $reading;
    $pairs=[['container'=>$container,'date'=>$date]];
    if ((!empty($reading['pairs']) && $reading['pairs']!==$pairs) || array_diff($reading['undated']??[],[$container])) return $reading;
    $reading['services'][0]['date']=$date;
    if ($tripRate) {
        $reading['services'][0]['type']='transport';
        $reading['services'][0]['fields']=['Y','CW','CX'];
    }
    $reading['pairs']=$pairs;
    $reading['undated']=[];
    $reading['state']='ready';
    return $reading;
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

function diadoc_carrier_pdf_register_services(string $text,?int $expectedTotal=null): array {
    if (diadoc_package_pdf_register_facts($text)===null) {
        return diadoc_carrier_period_register_services($text,$expectedTotal) ?: diadoc_carrier_city_register_services($text);
    }
    $baseColumn=$totalColumn=$idleHeading=$idleColumn=null;
    $services=[];
    foreach (preg_split('/\R/u',$text)?:[] as $line) {
        $base=mb_stripos($line,'Ставка за');
        $total=mb_stripos($line,'Сумма за рейс');
        $idle=mb_stripos($line,'Сверхнорм.прос');
        if ($base!==false && $baseColumn===null) $baseColumn=$base;
        if ($total!==false && $totalColumn===null) $totalColumn=$total;
        if ($idle!==false && $idleHeading===null) $idleHeading=$idle;
        if ($idleHeading!==null && $idleColumn===null && $idleHeading<mb_strlen($line)
            && ($rub=mb_stripos($line,'руб.',$idleHeading))!==false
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
        $services[]=diadoc_carrier_service_item('Ставка за рейс',$base,$id,$date,'register')+['registerTripTotalMinor'=>$total];
        if ($idle>0) $services[]=diadoc_carrier_service_item('Простой',$idle,$id,$date,'register');
        if ($total>$base+$idle) {
            $services[]=diadoc_carrier_service_item('Доплаты без денежной разбивки',$total-$base-$idle,$id,$date,'register');
        }
    }
    return $services;
}

function diadoc_carrier_period_register_services(string $text,?int $expectedTotal,?array $period=null): array {
    $period??=diadoc_period_register_range($text);
    if ($period===null) return [];
    ['from'=>$from,'to'=>$to]=$period;

    $column=null;
    $allowDriverSuffix=false;
    $pending=null;
    $services=[];
    $sum=0;
    $printed=null;
    $money='(?:\d+|\d{1,3}(?:\h\d{3})+)(?:[,.]\d{2})?';
    foreach (preg_split('/\R/u',$text)?:[] as $line) {
        if (preg_match('/\bпостановка\h+дата\h+время\h+(?:№|номер)\h+ктк\b.*\bставка(?:\h+длтк\b|\h*$)/iu',$line)) {
            $column=mb_stripos($line,'Ставка')-6;
            $allowDriverSuffix=!preg_match('/\bставка\h+длтк\b/iu',$line);
            continue;
        }
        if ($column===null) continue;
        if (preg_match('/^\h*итого\h*:?\h+('.$money.')\h*₽?\h*$/iuD',$line,$total)) {
            if ($printed!==null || $pending!==null) return [];
            $printed=diadoc_invoice_register_minor($total[1]);
            continue;
        }
        $tail=mb_substr($line,$column);
        $driverSuffix=$allowDriverSuffix ? '(?:[\p{L}.]+\h+)?' : '';
        $amount=preg_match('/^\h*'.$driverSuffix.'('.$money.')\h*₽?\h*$/uD',$tail,$rate)===1
            ? diadoc_invoice_register_minor($rate[1]) : null;
        $firstColumns=mb_substr($line,0,$column);
        if (!preg_match('/^\h*(\d{1,3})\h+.*?\b(\d{2}\.\d{2}\.\d{4})\h+(?:\d{1,2}[-:]\d{2}\h+)?([A-Z]{4}\d{7})\b/u',$firstColumns,$item)) {
            if ($amount!==null && preg_match('/^\h+$/uD',mb_substr($line,0,min(50,$column)))) {
                if ($printed!==null || $pending!==null) return [];
                $pending=$amount;
            }
            continue;
        }
        $date=diadoc_transport_numeric_date($item[2]);
        if ($printed!==null || (int)$item[1]!==count($services)+1 || $date===null || $date<$from || $date>$to
            || ($amount!==null && $pending!==null) || (trim($tail)!=='' && $amount===null)) return [];
        $amount??=$pending;
        $pending=null;
        if ($amount===null || $amount<=0) return [];
        $services[]=diadoc_carrier_service_item('Ставка за рейс',$amount,$item[3],$date,'register')+['registerTripTotalMinor'=>$amount];
        $sum+=$amount;
    }
    return $services && $printed===$sum && ($expectedTotal===null || $expectedTotal===$sum) ? $services : [];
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
