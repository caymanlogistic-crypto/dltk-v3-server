<?php
declare(strict_types=1);

function trip_billing_group_source_options(): array {
    $result=[];
    foreach (trip_billing_source_columns(workspace_table('vyvoz')) as $code=>$label) {
        $result[]=['code'=>$code,'label'=>$label];
    }
    return $result;
}

function trip_billing_validate_groups(mixed $value): array {
    if (!is_array($value) || !array_is_list($value) || count($value)>20) {
        throw new ApiError('invalid_billing','Проверьте группы услуг в шаблоне.');
    }
    $result=$used=[];
    $allowed=array_fill_keys(['X','BF',...array_keys(TRIP_BILLING_STORAGE_PARTS),
        ...array_keys(TRIP_BILLING_TRANSPORT_EXTRAS),...WORKSPACE_TRIP_SERVICE_FIELDS],true);
    foreach ($value as $group) {
        $id=$group['id']??null;
        $label=$group['label']??null;
        $services=$group['services']??null;
        if (!is_string($id) || !preg_match('/^[a-z][a-z0-9-]{0,31}$/D',$id) || $id==='all' || isset($result[$id])
            || !is_string($label) || trim($label)==='' || mb_strlen($label)>80 || !is_array($services) || !array_is_list($services)) {
            throw new ApiError('invalid_billing','Проверьте названия и состав групп в шаблоне.');
        }
        foreach ($services as $key) {
            if (!is_string($key) || !isset($allowed[$key]) || isset($used[$key])) {
                throw new ApiError('invalid_billing','Каждая услуга может входить только в одну группу шаблона.');
            }
            $used[$key]=true;
        }
        $result[$id]=['id'=>$id,'label'=>trim($label),'services'=>$services];
    }
    return array_values($result);
}

function trip_billing_composition_keys(mixed $input): array {
    if (!is_array($input) || !array_is_list($input) || count($input)>1000
        || array_filter($input,static fn(mixed $key): bool=>!is_string($key) || !preg_match('/^[0-9]+:[A-Z0-9_]{1,12}$/D',$key))
        || count(array_unique($input))!==count($input)) {
        throw new ApiError('invalid_billing','Проверьте выбранные услуги.');
    }
    return $input;
}

function trip_billing_request_composition(array $input,array $ids): ?string {
    if (!array_key_exists('selectedKeys',$input)) return null;
    $keys=trip_billing_composition_keys($input['selectedKeys']);
    $manual=trip_billing_composition_manual_input($input['manualRows']??[]);
    $edits=$input['edits']??[];
    sort($keys,SORT_STRING);
    ksort($manual,SORT_STRING);
    ksort($edits,SORT_STRING);
    return hash('sha256',wjson([$ids,$keys,$manual,$edits,$input['billingGroup']??null,$input['contract']??null]));
}

function trip_billing_composition_manual_input(mixed $input): array {
    if (!is_array($input) || !array_is_list($input) || count($input)>200) {
        throw new ApiError('invalid_billing','Проверьте ручные услуги счёта.');
    }
    $result=[];
    foreach ($input as $line) {
        $record=$line['record']??null;
        $product=onec_data_guid($line['templateKey']??null);
        $gross=is_string($line['gross']??null) ? workspace_trip_amount_minor($line['gross']) : null;
        $sourceKey=$line['sourceKey']??null;
        if (!is_int($record) || $record<1 || $product===null || $gross===null || $gross<=0 || $gross>999999999
            || ($sourceKey!==null && (!is_string($sourceKey) || !preg_match('/^'.$record.':[A-Z0-9_]{1,12}$/D',$sourceKey)))) {
            throw new ApiError('invalid_billing','Проверьте рейс, сумму и источник ручной услуги.');
        }
        $key=$record.':'.trip_billing_manual_service($product);
        if (isset($result[$key])) throw new ApiError('invalid_billing','Ручная услуга уже добавлена для этого рейса.');
        $quantity=client_invoice_quantity(array_key_exists('quantity',$line) ? $line['quantity'] : '1');
        if ($quantity===null) {
            throw new ApiError('invalid_billing','Введите положительное количество ручной услуги с точностью до трёх знаков после запятой.');
        }
        $result[$key]=['record'=>$record,'templateKey'=>$product,'gross'=>workspace_trip_amount_label($gross),
            'sourceKey'=>$sourceKey];
        // Unit quantities keep the request fingerprint of drafts from before quantity entry.
        if (client_invoice_quantity_thousandths($quantity)!==1000) $result[$key]['quantity']=$quantity;
    }
    return $result;
}

function trip_billing_manual_service(string $product): string {
    // The existing source and claim schema permits up to 12 ASCII characters.
    return 'M'.strtoupper(substr(hash('sha256',$product),0,11));
}

function trip_billing_calculated_quantity(string $service,array $data,array $values): ?string {
    $days=$data['terminalItems']['clientStorageDays']??[];
    $quantity=match ($service) {
        'BF'=>(string)array_sum($days),
        'BF_SVH'=>(string)($days['BC']??''),
        'BF_TERMINAL'=>(string)($days['BE']??''),
        'BO'=>str_replace(',','.',trim((string)($values['BM']??''))),
        default=>'',
    };
    return client_invoice_quantity($quantity);
}

function trip_billing_price_for_quantity(int $gross,int $vat,?string $sourceQuantity): string {
    $net=workspace_trip_gross_to_net_minor($gross,$vat);
    if ($sourceQuantity!==null) {
        $quantity=client_invoice_quantity_thousandths($sourceQuantity);
        $net=intdiv($net*1000+intdiv($quantity,2),$quantity);
    }
    return workspace_trip_amount_label($net);
}

function trip_billing_unique_claim_sources(array $sources): array {
    $unique=[];
    foreach ($sources as $source) {
        foreach (array_unique([$source['service'],...array_values($source['extraClaims']??[])]) as $service) {
            $unique[$source['record'].':'.$service]=['record'=>$source['record'],'service'=>$service];
        }
    }
    return array_values($unique);
}

function trip_billing_source_basis(array $sources): array {
    $basis=[];
    foreach ($sources as $source) {
        $basis[$source['key']]=$source['inputBasis']??$source['basis'];
    }
    return $basis;
}

function trip_billing_group_for_service(string $service,array $groups): string {
    foreach ($groups as $group) {
        if (in_array($service,$group['services'],true)) return $group['id'];
    }
    return in_array('other',array_column($groups,'id'),true) ? 'other' : 'all';
}

function trip_billing_composition_view(array $sources,array $selected,array $options,array $manual,array $groups,array $records): array {
    $groups=array_column($groups,null,'id')+['all'=>['id'=>'all','label'=>'Услуги рейса']];
    $rows=[];
    $sumSources=[];
    foreach ($sources as $key=>$source) {
        $row=array_intersect_key($source,array_fill_keys(['record','row','service','group','line','original','sourceQuantity','basis'],true))
            +['key'=>$key];
        $rows[]=$row+['selected'=>isset($selected[$key])];
        $sumSources[]=array_intersect_key($row,array_fill_keys(['key','record','row','group'],true))
            +['original'=>workspace_trip_amount_label($source['original'])];
    }
    return ['rows'=>$rows,'sources'=>$sumSources,
        'records'=>array_values(array_map(static fn(array $row): array=>['record'=>$row['id'],'row'=>$row['row']],$records)),
        'groups'=>array_values(array_map(static fn(array $group): array=>array_intersect_key($group,['id'=>true,'label'=>true]),$groups)),
        'manualOptions'=>array_values(array_map(static fn(array $option): array=>array_diff_key($option,['preset'=>true]),$options)),
        'manualRows'=>array_values($manual)];
}

function trip_billing_refresh_composition_lines(array $composition,array $sources,array $lines): array {
    $sourcesByKey=array_combine(array_column($sources,'key'),$sources);
    $linesByKey=array_combine(array_keys($sourcesByKey),$lines);
    foreach ($composition['rows'] as &$row) {
        $key=$row['key'];
        if (!isset($linesByKey[$key])) continue;
        if (!empty($sourcesByKey[$key]['split'])) {
            $row['line']['text']=$linesByKey[$key]['text'];
        } else {
            $row['line']=$linesByKey[$key];
        }
    }
    unset($row);
    return $composition;
}

function trip_billing_composition_options(array $details,array $mapping,int $clientId): array {
    $bound=array_flip(trip_billing_client_scope($mapping,$clientId,$details['tripSourceColumns']??[]));
    $templates=array_diff_key(array_column($details['lines'],null,'product'),$bound);
    $products=client_invoice_products(array_keys($templates));
    $options=[];
    foreach (array_intersect_key($templates,$products) as $product=>$line) {
        $vat=workspace_expense_vat_rate($line['vat']??null);
        if ($vat===null) continue;
        $options[$product]=['key'=>$product,'label'=>$line['name']??$products[$product]['name'],
            'vat'=>$vat,'unit'=>$line['unit']??'','preset'=>array_replace($line,['vat'=>$vat,'included'=>true])];
    }
    return $options;
}

function trip_billing_composition_sources(array $chosen,array $manual,array $options,array $rows,array $claims,array $details): array {
    $totals=[];
    $manualSources=[];
    foreach ($manual as $key=>$spec) {
        $record=$spec['record'];
        $option=$options[$spec['templateKey']]??null;
        $parent=$spec['sourceKey'];
        $service=trip_billing_manual_service($spec['templateKey']);
        if (!$option || !isset($rows[$record]) || isset($claims[$record][$service])
            || ($parent===null && isset($rows[$record]['legacyGroups'][trip_billing_service_group($service)]))) {
            throw new ApiError('invalid_billing','Ручная услуга больше недоступна на выбранном рейсе.',409,['row'=>$record]);
        }
        $amount=workspace_trip_amount_minor($spec['gross']);
        if ($parent!==null) {
            if (!isset($chosen[$parent])) throw new ApiError('invalid_billing','Выберите исходную услугу для разбивки.');
            $totals[$parent]=($totals[$parent]??0)+$amount;
            if ($totals[$parent]>=$chosen[$parent]['original']) {
                throw new ApiError('invalid_billing','Сумма ручных строк должна быть меньше исходного начисления.');
            }
        }
        $businessGroup=$parent!==null ? $chosen[$parent]['group'] : trip_billing_group_for_service($service,$details['billingGroups']??[]);
        $preset=$option['preset'];
        $printed=trip_billing_print_text($preset['text']??'',$rows[$record]['printValues']??[]);
        if ($printed['missing'] || mb_strlen($printed['text'])>1000) {
            $messages=[];
            [$fillable,$denied]=trip_billing_missing_text_fields($printed['missing'],
                $rows[$record]['newTextFieldsVisible']??['M'=>true,'P'=>true]);
            if ($denied) $messages[]='Для текста ручной услуги нужен доступ к '.implode(', ',$denied);
            if ($fillable) $messages[]='Для текста ручной услуги заполните '.implode(', ',$fillable);
            $message=$messages ? implode('. ',$messages) : 'Сократите текст ручной услуги до 1 000 знаков';
            throw new ApiError('invalid_billing',$message,409,['row'=>$record]);
        }
        $quantity=$spec['quantity']??'1';
        $line=array_replace($preset,['text'=>$printed['text'],'quantity'=>$quantity,
            'price'=>trip_billing_price_for_quantity($amount,(int)$preset['vat'],$quantity)]);
        $manualSources[$key]=['record'=>$record,'row'=>$rows[$record]['row'],
            'service'=>$parent===null ? $service : $chosen[$parent]['service'],'group'=>$businessGroup,
            'original'=>$amount,'basis'=>hash('sha256',wjson([$line,$amount,$parent])),
            'sourceQuantity'=>$quantity,'line'=>trip_billing_source_gross_line($line,$amount,$quantity),
            'manual'=>true,'splitParent'=>$parent];
        if ($parent!==null) $manualSources[$key]['extraClaims']=[$service];
    }
    foreach ($totals as $key=>$subtracted) {
        $source=&$chosen[$key];
        $source['original']-=$subtracted;
        unset($source['sourceQuantity']);
        $source['split']=true;
        $source['line']['quantity']='1';
        $source['line']['price']=workspace_trip_amount_label(
            workspace_trip_gross_to_net_minor($source['original'],(int)$source['line']['vat']));
        $source['line']=trip_billing_source_gross_line($source['line'],$source['original']);
        $source['inputBasis']=$source['basis'];
        $source['basis']=hash('sha256',wjson([$source['basis'],$subtracted]));
        unset($source);
    }
    return $chosen+$manualSources;
}
